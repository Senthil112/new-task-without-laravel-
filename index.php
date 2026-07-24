<?php
session_start();
require_once 'db.php';

// Enable PDO error exceptions for easier debugging
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// 1. LOGIN CHECK
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$view = $_GET['view'] ?? 'today';
$active_project_id = !empty($_GET['project']) ? (int)$_GET['project'] : null;
$active_task_id = !empty($_GET['task']) ? (int)$_GET['task'] : null;

// 2. FETCH USER DETAILS
$stmtUser = $pdo->prepare("SELECT name, email FROM users WHERE id = ?");
$stmtUser->execute([$user_id]);
$currentUser = $stmtUser->fetch(PDO::FETCH_ASSOC);

$userName = $currentUser['name'] ?? $_SESSION['user_name'] ?? 'User';
$userInitial = strtoupper(substr($userName, 0, 1));

// HELPER: Ensures a valid project_id exists in database to prevent Foreign Key errors
function getValidProjectId($pdo, $user_id, $requested_project_id = null) {
    if ($requested_project_id) {
        $chk = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND user_id = ?");
        $chk->execute([$requested_project_id, $user_id]);
        $found = $chk->fetchColumn();
        if ($found) return (int)$found;
    }

    $fallbackStmt = $pdo->prepare("SELECT id FROM projects WHERE user_id = ? ORDER BY id ASC LIMIT 1");
    $fallbackStmt->execute([$user_id]);
    $existingId = $fallbackStmt->fetchColumn();

    if ($existingId) {
        return (int)$existingId;
    }

    // Auto-create default 'Inbox' project if user has zero projects
    $createStmt = $pdo->prepare("INSERT INTO projects (user_id, name) VALUES (?, 'Inbox')");
    $createStmt->execute([$user_id]);
    return (int)$pdo->lastInsertId();
}

// 3. POST HANDLER: ADD PROJECT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_project') {
    $projectName = trim($_POST['project_name'] ?? '');

    if (!empty($projectName)) {
        $stmt = $pdo->prepare("INSERT INTO projects (user_id, name) VALUES (?, ?)");
        $stmt->execute([$user_id, $projectName]);
        $newProjectId = $pdo->lastInsertId();
        
        header("Location: index.php?project=" . $newProjectId);
        exit;
    }
}

// 4. POST HANDLER: ADD TASK
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_task') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $due_date = !empty($_POST['due_date']) ? $_POST['due_date'] : date('Y-m-d');
    $priority = (int)($_POST['priority'] ?? 4);
    $parent_id = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
    
    // Safely Process Reminder / Duration Time
    $raw_reminder = !empty($_POST['reminder_time']) ? trim($_POST['reminder_time']) : null;
    $reminder_time = null;

    if ($raw_reminder !== null && $raw_reminder !== '') {
        $parsedTime = strtotime($raw_reminder);
        if ($parsedTime === false) {
            $parsedTime = strtotime('+' . $raw_reminder);
        }
        if ($parsedTime !== false) {
            $reminder_time = date('Y-m-d H:i:s', $parsedTime);
        } else {
            $reminder_time = $raw_reminder;
        }
    }

    // Resolve guaranteed existing project ID
    $posted_project_id = !empty($_POST['project_id']) ? (int)$_POST['project_id'] : $active_project_id;
    $project_id = getValidProjectId($pdo, $user_id, $posted_project_id);

    // Attachment file handler
    $attachmentPath = null;
    if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = 'uploads/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $fileTmpPath = $_FILES['attachment']['tmp_name'];
        $fileName = basename($_FILES['attachment']['name']);
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        $newFileName = time() . '_' . uniqid() . '.' . $fileExtension;
        $destPath = $uploadDir . $newFileName;

        if (move_uploaded_file($fileTmpPath, $destPath)) {
            $attachmentPath = $destPath;
        }
    }

    if (!empty($title)) {
        try {
            // Full schema, including parent_id (requires migration_add_parent_id.sql)
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, parent_id, title, description, due_date, priority, attachment, reminder_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$user_id, $project_id, $parent_id, $title, $description, $due_date, $priority, $attachmentPath, $reminder_time]);
        } catch (PDOException $e) {
            try {
                // Fallback: no parent_id column yet (migration not run) - saves as a normal top-level task
                $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment, reminder_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority, $attachmentPath, $reminder_time]);
            } catch (PDOException $e2) {
                try {
                    $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority, $attachmentPath]);
                } catch (PDOException $e3) {
                    $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority]);
                }
            }
        }
    }

    // If this was a sub-task, send the user back to the parent task's popup
    if ($parent_id) {
        header("Location: index.php?project=" . $project_id . "&task=" . $parent_id);
    } else {
        header("Location: index.php?project=" . $project_id);
    }
    exit;
}

// 4b. POST HANDLER: DELETE TASK (used by the "..." menu in the task popup)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_task') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);

    // Only allow deleting a task that belongs to this user
    $stmt = $pdo->prepare("SELECT attachment FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $taskToDelete = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($taskToDelete) {
        if (!empty($taskToDelete['attachment']) && file_exists($taskToDelete['attachment'])) {
            @unlink($taskToDelete['attachment']);
        }
        $stmt = $pdo->prepare("DELETE FROM tasks WHERE id = ? AND user_id = ?");
        $stmt->execute([$task_id, $user_id]);
        // Note: if migration_add_parent_id.sql has been run, ON DELETE CASCADE
        // automatically removes this task's sub-tasks too.
    }

    header("Location: index.php?project=" . $redirect_project_id);
    exit;
}

// 4d. POST HANDLER: DUPLICATE TASK (used by the "..." menu's Duplicate option)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'duplicate_task') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);

    $stmt = $pdo->prepare("SELECT * FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $original = $stmt->fetch(PDO::FETCH_ASSOC);
    $newTaskId = null;

    if ($original) {
        try {
            // Full schema (requires migration_add_parent_id.sql)
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, parent_id, title, description, due_date, priority, attachment, reminder_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $user_id,
                $original['project_id'],
                $original['parent_id'] ?? null,
                $original['title'] . ' (copy)',
                $original['description'],
                $original['due_date'],
                $original['priority'],
                $original['attachment'],
                $original['reminder_time'] ?? null,
            ]);
        } catch (PDOException $e) {
            // Fallback for a DB without parent_id yet
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $user_id,
                $original['project_id'],
                $original['title'] . ' (copy)',
                $original['description'],
                $original['due_date'],
                $original['priority'],
                $original['attachment'],
            ]);
        }
        $newTaskId = $pdo->lastInsertId();
    }

    if ($newTaskId) {
        header("Location: index.php?project=" . $redirect_project_id . "&task=" . $newTaskId);
    } else {
        header("Location: index.php?project=" . $redirect_project_id);
    }
    exit;
}

// 4c. POST HANDLER: ADD / REPLACE / REMOVE A TASK'S ATTACHMENT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_attachment') {
    $task_id = (int)($_POST['task_id'] ?? 0);
    $redirect_project_id = (int)($_POST['project_id'] ?? $active_project_id);

    $stmt = $pdo->prepare("SELECT attachment FROM tasks WHERE id = ? AND user_id = ?");
    $stmt->execute([$task_id, $user_id]);
    $existingTask = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existingTask) {
        if (!empty($_POST['remove_attachment'])) {
            if (!empty($existingTask['attachment']) && file_exists($existingTask['attachment'])) {
                @unlink($existingTask['attachment']);
            }
            $stmt = $pdo->prepare("UPDATE tasks SET attachment = NULL WHERE id = ? AND user_id = ?");
            $stmt->execute([$task_id, $user_id]);
        } elseif (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = 'uploads/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            $fileName = basename($_FILES['attachment']['name']);
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $newFileName = time() . '_' . uniqid() . '.' . $fileExtension;
            $destPath = $uploadDir . $newFileName;

            if (move_uploaded_file($_FILES['attachment']['tmp_name'], $destPath)) {
                if (!empty($existingTask['attachment']) && file_exists($existingTask['attachment'])) {
                    @unlink($existingTask['attachment']);
                }
                $stmt = $pdo->prepare("UPDATE tasks SET attachment = ? WHERE id = ? AND user_id = ?");
                $stmt->execute([$destPath, $task_id, $user_id]);
            }
        }
    }

    header("Location: index.php?project=" . $redirect_project_id . "&task=" . $task_id);
    exit;
}

// HELPER: Turns a flat list of tasks into a nested tree using parent_id.
// If the tasks table doesn't have parent_id yet (migration not run), every task
// is simply treated as a root task - so the app keeps working either way.
function buildTaskTree(array $flatTasks) {
    $byId = [];
    foreach ($flatTasks as $t) {
        $t['children'] = [];
        $byId[$t['id']] = $t;
    }

    $roots = [];
    foreach ($byId as $id => $t) {
        $parentId = $t['parent_id'] ?? null;
        if ($parentId && isset($byId[$parentId])) {
            $byId[$parentId]['children'][] = $id;
        } else {
            $roots[] = $id;
        }
    }

    return ['byId' => $byId, 'roots' => $roots];
}

// HELPER: Recursively prints a task row and its children, indented, with an
// expand/collapse chevron and a sub-task count badge when it has children.
function renderTaskNode($nodeId, array $tree, array $projectNamesById, $depth = 0) {
    $task = $tree['byId'][$nodeId];
    $childIds = $task['children'];
    $hasChildren = count($childIds) > 0;
    $parentId = $task['parent_id'] ?? '';

    echo '<div class="task-node">';
    echo '<div class="task-row" style="padding-left:' . ((int)$depth * 24) . 'px;"';
    echo ' data-id="' . (int)$task['id'] . '"';
    echo ' data-parent-id="' . htmlspecialchars((string)$parentId) . '"';
    echo ' data-children="' . htmlspecialchars(implode(',', $childIds)) . '"';
    echo ' data-title="' . htmlspecialchars($task['title']) . '"';
    echo ' data-description="' . htmlspecialchars($task['description'] ?? '') . '"';
    echo ' data-project="' . htmlspecialchars($projectNamesById[$task['project_id']] ?? 'Project') . '"';
    echo ' data-date="' . htmlspecialchars($task['due_date']) . '"';
    echo ' data-priority="' . (int)($task['priority'] ?? 4) . '"';
    echo ' data-reminder="' . htmlspecialchars(!empty($task['reminder_time']) && $task['reminder_time'] !== '0000-00-00 00:00:00' ? $task['reminder_time'] : '') . '"';
    echo ' data-attachment="' . htmlspecialchars($task['attachment'] ?? '') . '"';
    echo ' data-created="' . htmlspecialchars($task['created_at'] ?? '') . '"';
    echo ' onclick="openTaskDetail(this)">';

    if ($hasChildren) {
        echo '<span class="task-chevron" onclick="toggleTaskChildren(' . (int)$task['id'] . ', event)">⌄</span>';
    } else {
        echo '<span class="task-chevron-spacer"></span>';
    }

    echo '<span class="radio-check" onclick="event.stopPropagation()"></span>';
    echo '<div class="task-body">';
    echo '<div class="task-text">' . htmlspecialchars($task['title']) . '</div>';

    if ($hasChildren) {
        echo '<div class="task-subtask-badge">🔗 0/' . count($childIds) . '</div>';
    }
    if (!empty($task['description'])) {
        echo '<div class="task-desc">' . htmlspecialchars($task['description']) . '</div>';
    }
    if (!empty($task['reminder_time']) && $task['reminder_time'] !== '0000-00-00 00:00:00') {
        echo '<div class="task-reminder-badge">⏱️ ' . htmlspecialchars($task['reminder_time']) . '</div>';
    }
    if (!empty($task['attachment'])) {
        echo '<div class="task-attachment"><a href="' . htmlspecialchars($task['attachment']) . '" target="_blank" class="attachment-link">📎 Attachment (' . htmlspecialchars(basename($task['attachment'])) . ')</a></div>';
    }

    echo '</div>';
    echo '<div class="task-right-meta">' . htmlspecialchars($task['due_date']) . '</div>';
    echo '</div>'; // .task-row

    if ($hasChildren) {
        echo '<div class="task-children" id="children-' . (int)$task['id'] . '">';
        foreach ($childIds as $childId) {
            renderTaskNode($childId, $tree, $projectNamesById, $depth + 1);
        }
        echo '</div>';
    }

    echo '</div>'; // .task-node
}

// 5. FETCH PROJECTS & TASKS
$stmtProjects = $pdo->prepare("SELECT * FROM projects WHERE user_id = ? ORDER BY id ASC");
$stmtProjects->execute([$user_id]);
$all_projects = $stmtProjects->fetchAll(PDO::FETCH_ASSOC);
$projectNamesById = array_column($all_projects, 'name', 'id');

if ($active_project_id) {
    $stmtTasks = $pdo->prepare("SELECT * FROM tasks WHERE user_id = ? AND project_id = ? ORDER BY id ASC");
    $stmtTasks->execute([$user_id, $active_project_id]);
    $tasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);
    $taskTree = buildTaskTree($tasks);

    $stmtCurrentProject = $pdo->prepare("SELECT name FROM projects WHERE id = ?");
    $stmtCurrentProject->execute([$active_project_id]);
    $page_title = $stmtCurrentProject->fetchColumn() ?: 'Project';
} else {
    $stmtTasks = $pdo->prepare("SELECT * FROM tasks WHERE user_id = ? AND due_date = ? ORDER BY id DESC");
    $stmtTasks->execute([$user_id, date('Y-m-d')]);
    $tasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);
    $taskTree = buildTaskTree($tasks);
    $page_title = 'Today';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - Todoist</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .projects-header { display: flex; justify-content: space-between; align-items: center; padding: 12px 8px 6px; font-size: 13px; font-weight: 700; color: #666; position: relative; }
        .project-actions { display: flex; gap: 4px; }
        .icon-btn { background: none; border: none; cursor: pointer; padding: 2px 6px; border-radius: 4px; color: #666; font-size: 14px; }
        .icon-btn:hover { background-color: #e8e8e8; }

        /* FIXED DROPDOWN POSITIONING HERE */
        .dropdown-menu { 
            display: none; 
            position: absolute; 
            top: 100%; 
            left: 8px; /* Positioned to open towards the right, avoiding text overlap */
            background: #fff; 
            border: 1px solid #e5e5e5; 
            border-radius: 8px; 
            box-shadow: 0 4px 12px rgba(0,0,0,0.15); 
            width: 180px; 
            z-index: 100; 
            padding: 4px 0; 
        }
        .dropdown-menu.show { display: block; }
        .dropdown-item { display: flex; align-items: center; gap: 8px; padding: 8px 12px; font-size: 13px; color: #333; text-decoration: none; cursor: pointer; }
        .dropdown-item:hover { background: #f5f5f5; }

        /* USER ACCOUNT DROPDOWN */
        .user-header { position: relative; }
        .user-info { cursor: pointer; display: flex; align-items: center; gap: 6px; padding: 4px 8px; border-radius: 6px; }
        .user-info:hover { background-color: #eee; }

        .account-dropdown-menu {
            display: none;
            position: absolute;
            top: 45px;
            left: 8px;
            width: 240px;
            background: #ffffff;
            border: 1px solid #e5e5e5;
            border-radius: 10px;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
            z-index: 1000;
            padding: 6px 0;
            font-size: 13px;
        }
        .account-dropdown-menu.show { display: block; }

        .acc-menu-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 14px;
            color: #333;
            text-decoration: none;
            cursor: pointer;
        }
        .acc-menu-item:hover { background-color: #f5f5f5; }
        .acc-menu-item .item-left { display: flex; align-items: center; gap: 10px; }
        .acc-menu-item .shortcut { color: #888; font-size: 11px; }
        .acc-divider { height: 1px; background: #eee; margin: 4px 0; }

        /* PROJECT PAGE STYLES */
        .project-page-header { margin-bottom: 24px; }
        .project-title { font-size: 28px; font-weight: 700; color: #202020; margin: 0 0 4px 0; }
        .project-subtitle { font-size: 12px; color: #888; }

        /* Trigger Button */
        .btn-add-task-trigger {
            background: none;
            border: none;
            color: #de4c4a;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            padding: 6px 0;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 8px;
            margin-bottom: 20px;
        }
        .btn-add-task-trigger:hover { color: #b03634; }

        /* Inline Project Task Card */
        .project-add-task-card {
            border: 1px solid #e5e5e5;
            border-radius: 10px;
            padding: 12px 16px;
            background: #fff;
            box-shadow: 0 1px 4px rgba(0,0,0,0.06);
            margin-top: 10px;
            margin-bottom: 30px;
            position: relative;
        }
        .proj-task-title-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 14px;
            font-weight: 500;
            margin-bottom: 6px;
        }
        .proj-task-desc-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 13px;
            color: #666;
            margin-bottom: 12px;
        }
        .proj-chip-row {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 16px;
            flex-wrap: wrap;
            position: relative;
        }
        .proj-chip-btn {
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 12px;
            color: #555;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .proj-chip-btn:hover { background: #f5f5f5; }

        .proj-card-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-top: 1px solid #f0f0f0;
            padding-top: 12px;
        }
        .inline-project-select {
            border: 1px solid #ddd;
            border-radius: 6px;
            background: #f8f8f8;
            padding: 4px 8px;
            font-size: 12px;
            color: #333;
            outline: none;
            cursor: pointer;
        }
        .proj-footer-right {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .btn-cancel-inline {
            background: #f5f5f5;
            border: 1px solid #ddd;
            color: #444;
            padding: 6px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-cancel-inline:hover { background: #e8e8e8; }

        /* Dropdowns for Inline & Modal */
        .date-picker-wrapper, .reminder-trigger-wrapper { position: relative; }
        .date-dropdown, .reminder-dropdown-card {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            margin-top: 6px;
            background: #fff;
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            box-shadow: 0 4px 16px rgba(0,0,0,0.15);
            z-index: 1500;
            padding: 10px;
            width: 210px;
        }
        .date-option {
            display: flex;
            justify-content: space-between;
            padding: 6px 8px;
            font-size: 13px;
            border-radius: 4px;
            cursor: pointer;
        }
        .date-option:hover { background: #f5f5f5; }
        .date-day { color: #888; font-size: 11px; }

        /* POPUP FLOATING MODAL OVERLAY */
        .modal {
            display: none;
            position: fixed;
            top: 0; left: 0;
            width: 100vw; height: 100vh;
            background: rgba(0, 0, 0, 0.4);
            z-index: 2000;
            justify-content: center;
            align-items: flex-start;
            padding-top: 80px;
            box-sizing: border-box;
        }
        .modal-card {
            background: #fff;
            border-radius: 12px;
            width: 550px;
            max-width: 92%;
            padding: 20px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.25);
            position: relative;
            display: flex;
            flex-direction: column;
            gap: 12px;
            box-sizing: border-box;
        }
        .modal-title-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 16px;
            font-weight: 600;
            color: #202020;
        }
        .modal-desc-input {
            width: 100%;
            border: none;
            outline: none;
            font-size: 13px;
            color: #666;
        }
        .modal-footer-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 16px;
            padding-top: 12px;
            border-top: 1px solid #f0f0f0;
        }
        .btn-red-submit {
            background: #de4c4a;
            color: #fff;
            border: none;
            padding: 6px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-red-submit:hover { background: #b03634; }
        .btn-cancel {
            background: #f5f5f5;
            border: 1px solid #ddd;
            color: #444;
            padding: 6px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }

        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.4); z-index: 1000; justify-content: center; align-items: center; }
        .modal-overlay.show { display: flex; }
        .modal-container { background: #fff; border-radius: 10px; width: 450px; max-width: 90%; padding: 20px; box-shadow: 0 8px 24px rgba(0,0,0,0.18); position: relative; }
        .modal-header-row { font-size: 18px; font-weight: 700; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; }
        .close-btn { cursor: pointer; background: none; border: none; font-size: 18px; color: #888; }

        .form-field { margin-bottom: 14px; }
        .form-field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: #333; }
        .form-field input, .form-field textarea { width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 6px; font-size: 14px; box-sizing: border-box; }
        .form-field textarea { resize: vertical; height: 60px; }

        .modal-footer-btns { display: flex; justify-content: flex-end; gap: 8px; margin-top: 20px; }
        .btn-cancel-modal { background: #f5f5f5; border: 1px solid #ccc; padding: 8px 14px; border-radius: 6px; cursor: pointer; font-weight: 600; }
        .btn-red-modal { background: #e44232; color: #fff; border: none; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; }
        .btn-red-modal:hover { background: #c53727; }
    </style>
</head>
<body>
<div class="app-layout">

    <!-- SIDEBAR -->
    <aside class="sidebar">
        <div class="user-header">
            <div class="user-info" onclick="toggleAccountDropdown(event)">
                <span class="avatar"><?= htmlspecialchars($userInitial) ?></span>
                <span class="username"><?= htmlspecialchars($userName) ?></span>
                <span class="chevron">⌄</span>
            </div>
            <div class="header-actions">
                <button type="button" class="icon-btn" title="Notifications">🔔</button>
                <button type="button" class="icon-btn" title="Toggle Sidebar">📖</button>
            </div>

            <!-- ACCOUNT MENU DROPDOWN -->
            <div class="account-dropdown-menu" id="accountDropdown">
                <div class="acc-menu-item">
                    <div class="item-left">
                        <span class="avatar" style="width:20px; height:20px; font-size:11px; line-height:20px; text-align:center; display:inline-block; border-radius:50%; background:#058527; color:#fff; font-weight:bold;"><?= htmlspecialchars($userInitial) ?></span>
                        <div>
                            <strong><?= htmlspecialchars($userName) ?></strong>
                            <div style="font-size:11px; color:#888;"><?= count($tasks) ?>/5 tasks</div>
                        </div>
                    </div>
                    <span class="shortcut">O then P</span>
                </div>

                <div class="acc-divider"></div>

                <a href="#" class="acc-menu-item">
                    <div class="item-left"><span>⚙️</span> Settings</div>
                    <span class="shortcut">O then S</span>
                </a>
                <a href="#" class="acc-menu-item">
                    <div class="item-left"><span>➕</span> Add a team</div>
                </a>

                <div class="acc-divider"></div>

                <a href="#" class="acc-menu-item">
                    <div class="item-left"><span>📊</span> Reporting</div>
                    <span class="shortcut">G then A</span>
                </a>
                <a href="#" class="acc-menu-item">
                    <div class="item-left"><span>🖨️</span> Print</div>
                    <span class="shortcut">Ctrl P</span>
                </a>
                <a href="#" class="acc-menu-item">
                    <div class="item-left"><span>🎁</span> What's new</div>
                </a>

                <div class="acc-divider"></div>

                <a href="#" class="acc-menu-item" style="color: #e44232;">
                    <div class="item-left"><span>💥</span> Upgrade your team</div>
                </a>

                <div class="acc-divider"></div>

                <a href="#" class="acc-menu-item">
                    <div class="item-left"><span>🔄</span> Sync</div>
                    <span class="shortcut">14 minutes ago</span>
                </a>

                <div class="acc-divider"></div>

                <a href="logout.php" class="acc-menu-item">
                    <div class="item-left"><span>🚪</span> Log out</div>
                </a>

                <div class="acc-divider"></div>

                <div style="padding: 6px 14px; font-size: 11px; color: #888;">
                    v11099 · <a href="#" style="color:#e44232; text-decoration:none;">Changelog</a>
                </div>
            </div>
        </div>

        <!-- SIDEBAR ADD TASK -->
        <div class="add-task-row">
            <button type="button" class="btn-add-task-round" onclick="openModal('addTaskModal')">
                <span class="plus-circle">+</span>
                <span class="add-task-text">Add task</span>
            </button>
            <span class="productivity-icon" title="Activity">📊</span>
        </div>

        <div class="sidebar-section">
            <div class="projects-header">
                <span>My Projects</span>
                <div class="project-actions">
                    <button type="button" class="icon-btn" onclick="toggleProjectDropdown(event)">+</button>
                    <button type="button" class="icon-btn">˅</button>
                </div>

                <div class="dropdown-menu" id="projectDropdown">
                    <div class="dropdown-item" onclick="openProjectModal()">
                        <span>#</span> Add project
                    </div>
                    <div class="dropdown-item">
                        <span>🎨</span> Browse templates
                    </div>
                </div>
            </div>

            <div class="section-items">
                <?php foreach ($all_projects as $p): ?>
                    <?php if (empty($p['is_workspace'])): ?>
                        <a href="index.php?project=<?= $p['id'] ?>" class="nav-item sub-item <?= $active_project_id == $p['id'] ? 'active' : '' ?>">
                            <span class="hash">#</span> <?= htmlspecialchars($p['name']) ?>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>
    </aside>

    <!-- MAIN CONTENT AREA -->
    <main class="main-content">
        <div class="content-wrapper" style="padding-top: 30px;">
            
            <!-- Project Header -->
            <div class="project-page-header">
                <h1 class="project-title"><?= htmlspecialchars($page_title) ?></h1>
                <div class="project-subtitle">finished this month</div>
            </div>

            <!-- Existing Tasks List (rendered as a nested tree of sub-tasks) -->
            <div class="task-container">
                <?php foreach ($taskTree['roots'] as $rootId): ?>
                    <?php renderTaskNode($rootId, $taskTree, $projectNamesById, 0); ?>
                <?php endforeach; ?>
            </div>

            <!-- Inline "+ Add task" trigger button -->
            <button type="button" class="btn-add-task-trigger" id="btnShowProjectInlineTask" onclick="showProjectInlineTaskForm()">
                <span>+</span> Add task
            </button>

            <!-- FULLY INTERACTIVE INLINE ADD TASK FORM -->
            <form action="index.php<?= $active_project_id ? '?project=' . htmlspecialchars($active_project_id) : '' ?>" method="POST" enctype="multipart/form-data" class="project-add-task-card" id="projectInlineTaskForm" style="display: none;">
                <input type="hidden" name="action" value="add_task">
                <input type="hidden" name="due_date" id="inlineDueDateInput" value="<?= date('Y-m-d') ?>">
                <input type="hidden" name="reminder_time" id="inlineReminderInput" value="">

                <input type="text" name="title" class="proj-task-title-input" placeholder="Task name" required autofocus>
                <input type="text" name="description" class="proj-task-desc-input" placeholder="Description">

                <div class="proj-chip-row">
                    <!-- Inline Date Button -->
                    <div class="date-picker-wrapper">
                        <button type="button" class="proj-chip-btn" onclick="toggleInlineDatePicker(event)">
                            📅 <span id="inlineSelectedDateText">Today</span>
                        </button>
                        <div id="inlineDatePickerDropdown" class="date-dropdown">
                            <div class="date-option" onclick="selectInlineQuickDate('Today', '<?= date('Y-m-d') ?>')">
                                <span>📅 Today</span> <span class="date-day"><?= date('D') ?></span>
                            </div>
                            <div class="date-option" onclick="selectInlineQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')">
                                <span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span>
                            </div>
                            <div class="date-option" onclick="selectInlineQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')">
                                <span>🛋️ This weekend</span> <span class="date-day">Sat</span>
                            </div>
                            <div class="date-custom-picker" style="padding: 6px 8px;">
                                <label style="font-size: 11px;">Pick date:</label>
                                <input type="date" id="inlineCustomDateInput" style="width: 100%; border: 1px solid #ccc; border-radius: 4px;" onchange="selectInlineCustomDate(this.value)">
                            </div>
                        </div>
                    </div>

                    <!-- Inline Attachment Button -->
                    <div class="attachment-wrapper">
                        <button type="button" class="proj-chip-btn" onclick="triggerInlineFileInput()">
                            📎 <span id="inlineAttachmentLabel">Attachment</span>
                        </button>
                        <input type="file" name="attachment" id="inlineFileInput" style="display: none;" onchange="updateInlineFileName(this)">
                    </div>

                    <!-- Inline Priority Selector -->
                    <div class="priority-wrapper">
                        <select name="priority" class="proj-chip-btn" style="border:1px solid #ddd; padding:3px 6px;">
                            <option value="4">🚩 Priority 4</option>
                            <option value="3">🚩 Priority 3</option>
                            <option value="2">🚩 Priority 2</option>
                            <option value="1">🚩 Priority 1</option>
                        </select>
                    </div>
                    
                    <!-- Inline Reminders Duration Dropdown -->
                    <div class="reminder-trigger-wrapper">
                        <button type="button" class="proj-chip-btn" onclick="toggleInlineReminderPicker(event)">
                            ⏰ <span id="inlineSelectedReminderText">Reminders</span>
                        </button>
                        <div id="inlineReminderPickerDropdown" class="reminder-dropdown-card">
                            <div style="font-size: 12px; font-weight: 600; margin-bottom: 6px;">Duration</div>
                            <div style="display: flex; gap: 6px; margin-bottom: 8px;">
                                <input type="number" id="inlineInputHours" class="modal-desc-input" placeholder="0 hrs" min="0" max="99" style="border: 1px solid #ccc; padding: 4px; border-radius: 4px; width: 50%;">
                                <input type="number" id="inlineInputMinutes" class="modal-desc-input" placeholder="0 mins" min="0" max="59" style="border: 1px solid #ccc; padding: 4px; border-radius: 4px; width: 50%;">
                            </div>
                            <button type="button" class="btn-red-submit" style="width: 100%; font-size: 12px;" onclick="saveInlineReminder()">Add duration</button>
                        </div>
                    </div>

                    <button type="button" class="proj-chip-btn">•••</button>
                </div>

                <div class="proj-card-footer">
                    <div class="project-selector">
                        <span>📥</span>
                        <select name="project_id" class="inline-project-select">
                            <?php foreach ($all_projects as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= $active_project_id == $p['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($p['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="proj-footer-right">
                        <button type="button" class="btn-cancel-inline" onclick="hideProjectInlineTaskForm()">Cancel</button>
                        <button type="submit" class="btn-red-submit">Add task</button>
                    </div>
                </div>
            </form>

        </div>
    </main>

</div>

<!-- ADD PROJECT MODAL -->
<div class="modal-overlay" id="addProjectModal">
    <div class="modal-container">
        <div class="modal-header-row">
            <span>Add project</span>
            <button type="button" class="close-btn" onclick="closeProjectModal()">✕</button>
        </div>
        <form method="POST" action="index.php">
            <input type="hidden" name="action" value="add_project">
            
            <div class="form-field">
                <label for="pname">Name</label>
                <input type="text" id="pname" name="project_name" maxlength="120" placeholder="Project name" required>
            </div>

            <div class="form-field">
                <label for="pdesc">Description</label>
                <textarea id="pdesc" name="project_description" placeholder="Add a description"></textarea>
            </div>

            <div class="modal-footer-btns">
                <button type="button" class="btn-cancel-modal" onclick="closeProjectModal()">Cancel</button>
                <button type="submit" class="btn-red-modal">Add</button>
            </div>
        </form>
    </div>
</div>

<!-- FLOATING QUICK ADD TASK POPUP -->
<div id="addTaskModal" class="modal">
    <div class="modal-card">
        <form action="index.php<?= $active_project_id ? '?project=' . htmlspecialchars($active_project_id) : '' ?>" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add_task">
            <input type="hidden" name="reminder_time" id="reminderTimeInput" value="">
            <input type="hidden" name="due_date" id="dueDateInput" value="<?= date('Y-m-d') ?>">
            
            <input type="text" name="title" class="modal-title-input" placeholder="Task name" required autofocus>
            <input type="text" name="description" class="modal-desc-input" placeholder="Description">

            <div class="proj-chip-row" style="margin-top: 10px;">
                <div class="date-picker-wrapper">
                    <button type="button" class="proj-chip-btn" id="datePickerBtn" onclick="toggleDatePicker(event)">
                        📅 <span id="selectedDateText">Date</span>
                    </button>

                    <div id="datePickerDropdown" class="date-dropdown">
                        <div class="date-option" onclick="selectQuickDate('Today', '<?= date('Y-m-d') ?>')">
                            <span>📅 Today</span> <span class="date-day"><?= date('D') ?></span>
                        </div>
                        <div class="date-option" onclick="selectQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')">
                            <span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span>
                        </div>
                        <div class="date-option" onclick="selectQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')">
                            <span>🛋️ This weekend</span> <span class="date-day">Sat</span>
                        </div>
                        <div class="date-custom-picker" style="padding: 6px 8px;">
                            <label style="font-size: 11px;">Pick date:</label>
                            <input type="date" id="customDateInput" style="width:100%; border:1px solid #ccc; border-radius:4px;" onchange="selectCustomDate(this.value)">
                        </div>
                    </div>
                </div>

                <div class="attachment-wrapper">
                    <button type="button" class="proj-chip-btn" onclick="triggerFileInput()">
                        📎 <span id="attachmentLabel">Attachment</span>
                    </button>
                    <input type="file" name="attachment" id="modalFileInput" style="display: none;" onchange="updateFileName(this)">
                </div>

                <div class="priority-wrapper">
                    <select name="priority" class="proj-chip-btn" style="border:1px solid #ddd; padding:4px 8px;">
                        <option value="4">🚩 Priority 4</option>
                        <option value="3">🚩 Priority 3</option>
                        <option value="2">🚩 Priority 2</option>
                        <option value="1">🚩 Priority 1</option>
                    </select>
                </div>
                
                <div class="reminder-trigger-wrapper">
                    <button type="button" class="proj-chip-btn" onclick="toggleReminderPicker(event)">
                        ⏱️ <span id="selectedReminderText">Reminders</span>
                    </button>

                    <div id="reminderPickerDropdown" class="reminder-dropdown-card">
                        <div style="font-size: 12px; font-weight: 600; margin-bottom: 6px;">Duration</div>
                        <div style="display:flex; gap: 4px; margin-bottom: 8px;">
                            <input type="number" id="inputHours" class="modal-desc-input" placeholder="0 hrs" min="0" max="99" style="border:1px solid #ccc; padding:4px; border-radius:4px;">
                            <input type="number" id="inputMinutes" class="modal-desc-input" placeholder="0 mins" min="0" max="59" style="border:1px solid #ccc; padding:4px; border-radius:4px;">
                        </div>

                        <button type="button" class="btn-red-submit" style="width: 100%; font-size:12px;" onclick="saveReminder()">Add duration</button>
                    </div>
                </div>

                <button type="button" class="proj-chip-btn">•••</button>
            </div>

            <div class="modal-footer-row">
                <div class="project-selector">
                    <span>📥</span>
                    <select name="project_id" class="inline-project-select">
                        <?php foreach ($all_projects as $p): ?>
                            <option value="<?= $p['id'] ?>" <?= $active_project_id == $p['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="footer-buttons" style="display:flex; gap:8px;">
                    <button type="button" class="btn-cancel" onclick="closeModal('addTaskModal')">Cancel</button>
                    <button type="submit" class="btn-red-submit">Add task</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- TASK DETAIL POPUP (opened when clicking a task row) -->
<div id="taskDetailModal" class="modal">
    <div class="task-detail-card">
        <div class="task-detail-topbar">
            <span class="td-project-crumb"># <span id="tdProjectCrumb">Project</span></span>
            <div class="td-topbar-actions">
                <div class="td-more-wrapper" style="position:relative;">
                    <button type="button" class="icon-btn" title="More" onclick="toggleTdMoreMenu(event)">•••</button>
                    <div id="tdMoreMenu" class="dropdown-menu td-more-menu" style="left:auto; right:0; margin-left:0;">
                        <div class="td-more-menu-header" id="tdAddedOn">Added on —</div>
                        <div class="dropdown-item" onclick="duplicateCurrentTask()">📄 Duplicate</div>
                        <div class="dropdown-item" onclick="copyTaskLink()"><span>🔗 Copy link to task</span><span class="td-shortcut-hint">Ctrl C</span></div>
                        <div class="dropdown-item" onclick="addCommentsViaEmail()">✉️ Add comments via email</div>
                        <div class="dropdown-item" onclick="viewActivity()">📊 View activity</div>
                        <div class="dropdown-item" onclick="printTask()">🖨️ Print</div>
                        <div class="dropdown-item" onclick="addExtension()">🧩 Add extension...</div>
                        <div class="dropdown-item" style="color:#dc4c3e;" onclick="deleteCurrentTask()"><span>🗑️ Delete</span><span class="td-shortcut-hint">Delete</span></div>
                    </div>
                </div>

                <form id="duplicateTaskForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="duplicate_task">
                    <input type="hidden" name="task_id" id="duplicateTaskIdInput" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                </form>

                <button type="button" class="icon-btn" title="Close" onclick="closeModal('taskDetailModal')">✕</button>
            </div>
        </div>

        <div class="task-detail-body">
            <div class="task-detail-main">
                <div class="td-breadcrumb" id="tdBreadcrumb" style="display:none;" onclick="openParentTask()">
                    <span class="radio-check" style="width:12px;height:12px;"></span>
                    <span id="tdBreadcrumbTitle">Parent</span>
                    <span class="td-breadcrumb-count">🔗 <span id="tdBreadcrumbCount">0</span></span>
                    <span>›</span>
                </div>

                <div class="td-title-row">
                    <span class="radio-check"></span>
                    <div class="td-title" id="tdTitle">Task name</div>
                </div>
                <div class="td-description" id="tdDescription"></div>

                <!-- TASK ATTACHMENT (persisted - add/replace/remove save to the DB immediately) -->
                <div class="td-attachment-row" id="tdAttachmentExisting" style="display:none;">
                    <a href="#" id="tdAttachmentLink" target="_blank" class="attachment-link">📎 <span id="tdAttachmentName"></span></a>
                    <span class="td-attachment-action" onclick="triggerTdAttachmentReplace()">✏️ Edit</span>
                    <span class="td-attachment-action" style="color:#dc4c3e;" onclick="removeTdAttachment()">🗑️ Delete</span>
                </div>
                <a href="#" class="td-add-attachment" id="tdAddAttachmentLink" onclick="event.preventDefault(); triggerTdAttachmentReplace()">📎 Add attachment</a>

                <form id="tdAttachmentForm" method="POST" enctype="multipart/form-data" style="display:none;">
                    <input type="hidden" name="action" value="update_attachment">
                    <input type="hidden" name="task_id" id="tdAttachmentTaskId" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="file" name="attachment" id="tdAttachmentFileInput" onchange="this.form.submit()">
                </form>
                <form id="tdAttachmentRemoveForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="update_attachment">
                    <input type="hidden" name="task_id" id="tdAttachmentRemoveTaskId" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="hidden" name="remove_attachment" value="1">
                </form>
                <form id="deleteTaskForm" method="POST" style="display:none;">
                    <input type="hidden" name="action" value="delete_task">
                    <input type="hidden" name="task_id" id="deleteTaskIdInput" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                </form>

                <!-- SUB-TASKS (real data, pulled from the current task's children) -->
                <div class="td-subtasks-header" id="tdSubtasksHeader" style="display:none;">
                    <span id="tdSubtasksChevron">⌄</span> Sub-tasks <span id="tdSubtasksCount">0/0</span>
                </div>
                <div class="td-subtasks-list" id="tdSubtasksList"></div>


                <!-- ADD SUB-TASK (real form - saves to the database as a child of this task) -->
                <a href="#" class="td-add-subtask" id="btnShowSubtask" onclick="event.preventDefault(); showSubtaskForm()">+ Add sub-task</a>

                <form class="td-subtask-card" id="subtaskCard" style="display:none;" method="POST" action="index.php?project=<?= (int)$active_project_id ?>" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="add_task">
                    <input type="hidden" name="parent_id" id="subtaskParentIdInput" value="">
                    <input type="hidden" name="project_id" value="<?= (int)$active_project_id ?>">
                    <input type="hidden" name="due_date" id="subtaskDueDateInput" value="<?= date('Y-m-d') ?>">
                    <input type="hidden" name="reminder_time" id="subtaskReminderInput" value="">

                    <input type="text" name="title" class="td-subtask-title" id="subtaskTitleInput" placeholder="Task name" required>
                    <input type="text" name="description" class="td-subtask-desc" placeholder="Description">

                    <div class="td-subtask-chip-row">
                        <div class="date-picker-wrapper">
                            <button type="button" class="proj-chip-btn" onclick="toggleSubtaskDatePicker(event)">
                                📅 <span id="subtaskDateText">Date</span>
                            </button>
                            <div id="subtaskDateDropdown" class="date-dropdown">
                                <div class="date-option" onclick="selectSubtaskQuickDate('Today', '<?= date('Y-m-d') ?>')"><span>📅 Today</span> <span class="date-day"><?= date('D') ?></span></div>
                                <div class="date-option" onclick="selectSubtaskQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')"><span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span></div>
                                <div class="date-option" onclick="selectSubtaskQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')"><span>🛋️ This weekend</span> <span class="date-day">Sat</span></div>
                                <div class="date-custom-picker" style="padding:6px 8px;">
                                    <label style="font-size:11px;">Pick date:</label>
                                    <input type="date" style="width:100%; border:1px solid #ccc; border-radius:4px;" onchange="selectSubtaskQuickDate(this.value, this.value)">
                                </div>
                            </div>
                        </div>

                        <div class="attachment-wrapper">
                            <button type="button" class="proj-chip-btn" onclick="triggerSubtaskFileInput()">
                                📎 <span id="subtaskAttachmentLabel">Attachment</span>
                            </button>
                            <input type="file" name="attachment" id="subtaskFileInput" style="display: none;" onchange="updateSubtaskFileName(this)">
                        </div>

                        <select name="priority" class="proj-chip-btn select-chip" id="subtaskPrioritySelect" style="border:1px solid #ddd;">
                            <option value="4">🚩 Priority 4</option>
                            <option value="3">🚩 Priority 3</option>
                            <option value="2">🚩 Priority 2</option>
                            <option value="1">🚩 Priority 1</option>
                        </select>

                        <div class="reminder-trigger-wrapper">
                            <button type="button" class="proj-chip-btn" onclick="toggleSubtaskReminderPicker(event)">
                                ⏰ <span id="subtaskReminderText">Reminders</span>
                            </button>
                            <div id="subtaskReminderDropdown" class="reminder-dropdown-card">
                                <div style="font-size:12px; font-weight:600; margin-bottom:6px;">Duration</div>
                                <div style="display:flex; gap:6px; margin-bottom:8px;">
                                    <input type="number" id="subtaskInputHours" placeholder="0 hrs" min="0" max="99" style="border:1px solid #ccc; padding:4px; border-radius:4px; width:50%;">
                                    <input type="number" id="subtaskInputMinutes" placeholder="0 mins" min="0" max="59" style="border:1px solid #ccc; padding:4px; border-radius:4px; width:50%;">
                                </div>
                                <button type="button" class="btn-red-submit" style="width:100%; font-size:12px;" onclick="saveSubtaskReminder()">Add duration</button>
                            </div>
                        </div>

                        <button type="button" class="proj-chip-btn">•••</button>
                    </div>

                    <div class="td-subtask-footer">
                        <span class="td-subtask-project"># <span id="subtaskProjectLabel">Project</span> ⌄</span>
                        <div class="footer-buttons" style="display:flex; gap:8px;">
                            <button type="button" class="btn-cancel" onclick="hideSubtaskForm()">Cancel</button>
                            <button type="submit" class="btn-red-submit">Add task</button>
                        </div>
                    </div>
                </form>

                <div class="td-divider"></div>

                <!-- COMMENTS -->
                <div class="td-comments-header" onclick="toggleComments()">
                    <span id="commentsChevron">⌄</span> Comments <span id="commentsCount">0</span>
                </div>
                <div class="td-comments-list" id="commentsList"></div>

                <div class="td-comment-box">
                    <div class="td-comment-row">
                        <span class="avatar" style="width:26px;height:26px;font-size:12px;"><?= htmlspecialchars($userInitial) ?></span>
                        <textarea id="commentInput" class="td-comment-input" placeholder="Comment"></textarea>
                    </div>
                    <div class="td-comment-pending-file" id="commentPendingFile" style="display:none;">
                        📎 <span id="commentPendingFileName"></span>
                        <span class="td-comment-remove-file" onclick="clearPendingCommentFile()">✕</span>
                    </div>
                    <input type="file" id="commentFileInput" style="display:none;" onchange="handleCommentFile(this)">
                    <div class="td-comment-footer">
                        <div class="td-comment-icons">
                            <span title="Attach" onclick="document.getElementById('commentFileInput').click()">📎</span>
                            <span title="Voice">🎤</span>
                            <span title="Emoji">😊</span>
                            <span title="Template">📋</span>
                        </div>
                        <div class="footer-buttons" style="display:flex; gap:8px;">
                            <button type="button" class="btn-cancel" onclick="document.getElementById('commentInput').value=''; clearPendingCommentFile();">Cancel</button>
                            <button type="button" class="btn-red-submit" onclick="submitComment()">Comment</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="task-detail-sidebar">
                <div class="td-field">
                    <div class="td-field-label">Project</div>
                    <div class="td-field-value" id="tdProject"># Project</div>
                </div>

                <div class="td-field date-picker-wrapper">
                    <div class="td-field-label">Date</div>
                    <div class="td-field-value" id="tdDate" onclick="toggleTdDatePicker(event)">+ Add date</div>
                    <div id="tdDateDropdown" class="date-dropdown" style="left:auto; right:0;">
                        <div class="date-option" onclick="selectTdQuickDate('Today', '<?= date('Y-m-d') ?>')"><span>📅 Today</span> <span class="date-day"><?= date('D') ?></span></div>
                        <div class="date-option" onclick="selectTdQuickDate('Tomorrow', '<?= date('Y-m-d', strtotime('+1 day')) ?>')"><span>🌅 Tomorrow</span> <span class="date-day"><?= date('D', strtotime('+1 day')) ?></span></div>
                        <div class="date-option" onclick="selectTdQuickDate('This weekend', '<?= date('Y-m-d', strtotime('next Saturday')) ?>')"><span>🛋️ This weekend</span> <span class="date-day">Sat</span></div>
                        <div class="date-custom-picker" style="padding:6px 8px;">
                            <label style="font-size:11px;">Pick date:</label>
                            <input type="date" style="width:100%; border:1px solid #ccc; border-radius:4px;" onchange="selectTdQuickDate(this.value, this.value)">
                        </div>
                    </div>
                </div>

                <div class="td-field">
                    <div class="td-field-label">Priority</div>
                    <select class="td-field-value td-select" id="tdPrioritySelect">
                        <option value="4">🚩 P4</option>
                        <option value="3">🚩 P3</option>
                        <option value="2">🚩 P2</option>
                        <option value="1">🚩 P1</option>
                    </select>
                </div>

                <div class="td-field reminder-trigger-wrapper">
                    <div class="td-field-label">Reminders</div>
                    <div class="td-field-value" id="tdReminder" onclick="toggleTdReminderPicker(event)">+ Add reminder</div>
                    <div id="tdReminderDropdown" class="reminder-dropdown-card" style="left:auto; right:0;">
                        <div style="font-size:12px; font-weight:600; margin-bottom:6px;">Duration</div>
                        <div style="display:flex; gap:6px; margin-bottom:8px;">
                            <input type="number" id="tdInputHours" placeholder="0 hrs" min="0" max="99" style="border:1px solid #ccc; padding:4px; border-radius:4px; width:50%;">
                            <input type="number" id="tdInputMinutes" placeholder="0 mins" min="0" max="59" style="border:1px solid #ccc; padding:4px; border-radius:4px; width:50%;">
                        </div>
                        <button type="button" class="btn-red-submit" style="width:100%; font-size:12px;" onclick="saveTdReminder()">Add duration</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
window.currentUserName = <?= json_encode($userName) ?>;
window.currentUserInitial = <?= json_encode($userInitial) ?>;

/* Inline Project Add Task Toggle Functions */
function showProjectInlineTaskForm() {
    document.getElementById('btnShowProjectInlineTask').style.display = 'none';
    document.getElementById('projectInlineTaskForm').style.display = 'block';
}

function hideProjectInlineTaskForm() {
    document.getElementById('projectInlineTaskForm').style.display = 'none';
    document.getElementById('btnShowProjectInlineTask').style.display = 'inline-flex';
}

/* User Account Dropdown Logic */
function toggleAccountDropdown(e) {
    e.stopPropagation();
    const dropdown = document.getElementById('accountDropdown');
    dropdown.classList.toggle('show');
}

/* My Projects Dropdown & Modal Logic */
function toggleProjectDropdown(e) {
    e.stopPropagation();
    const dropdown = document.getElementById('projectDropdown');
    dropdown.classList.toggle('show');
}

function openProjectModal() {
    document.getElementById('projectDropdown').classList.remove('show');
    document.getElementById('addProjectModal').classList.add('show');
}

function closeProjectModal() {
    document.getElementById('addProjectModal').classList.remove('show');
}

/* Task Detail Popup (2nd popup) */
let currentTaskId = null;
let commentsStore = {}; // client-side only: { taskId: [ {text, time}, ... ] }

function openTaskDetail(row) {
    currentTaskId = row.dataset.id;

    document.getElementById('tdTitle').textContent = row.dataset.title || '';

    const desc = row.dataset.description || '';
    const descEl = document.getElementById('tdDescription');
    descEl.textContent = desc;
    descEl.style.display = desc ? 'block' : 'none';

    const project = row.dataset.project || 'Project';
    document.getElementById('tdProjectCrumb').textContent = project;
    document.getElementById('tdProject').textContent = '# ' + project;
    document.getElementById('subtaskProjectLabel').textContent = project;

    document.getElementById('tdDate').textContent = row.dataset.date ? row.dataset.date : '+ Add date';

    document.getElementById('tdPrioritySelect').value = row.dataset.priority || '4';

    document.getElementById('tdReminder').textContent = row.dataset.reminder ? ('⏱️ ' + row.dataset.reminder) : '+ Add reminder';

    // "Added on" (needs migration_add_created_at.sql - falls back gracefully if not run yet)
    if (row.dataset.created) {
        const d = new Date(row.dataset.created.replace(' ', 'T'));
        const formatted = isNaN(d) ? row.dataset.created : d.toLocaleString(undefined, {
            month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
        });
        document.getElementById('tdAddedOn').textContent = 'Added on ' + formatted;
    } else {
        document.getElementById('tdAddedOn').textContent = 'Added date unavailable';
    }

    // Attachment (persisted): show existing file with Edit/Delete, or an "Add attachment" link
    const attachment = row.dataset.attachment || '';
    document.getElementById('tdAttachmentTaskId').value = currentTaskId;
    document.getElementById('tdAttachmentRemoveTaskId').value = currentTaskId;
    if (attachment) {
        document.getElementById('tdAttachmentExisting').style.display = 'flex';
        document.getElementById('tdAddAttachmentLink').style.display = 'none';
        document.getElementById('tdAttachmentLink').href = attachment;
        document.getElementById('tdAttachmentName').textContent = attachment.split('/').pop();
    } else {
        document.getElementById('tdAttachmentExisting').style.display = 'none';
        document.getElementById('tdAddAttachmentLink').style.display = 'inline-block';
    }

    // Breadcrumb: show the immediate parent task, if any
    const breadcrumb = document.getElementById('tdBreadcrumb');
    const parentId = row.dataset.parentId;
    if (parentId) {
        const parentRow = document.querySelector('.task-row[data-id="' + parentId + '"]');
        if (parentRow) {
            const parentChildren = (parentRow.dataset.children || '').split(',').filter(Boolean);
            document.getElementById('tdBreadcrumbTitle').textContent = parentRow.dataset.title;
            document.getElementById('tdBreadcrumbCount').textContent = parentChildren.length;
            breadcrumb.style.display = 'flex';
        } else {
            breadcrumb.style.display = 'none';
        }
    } else {
        breadcrumb.style.display = 'none';
    }

    // Sub-tasks: real children of this task, pulled straight from the DB-rendered rows
    const childIds = (row.dataset.children || '').split(',').filter(Boolean);
    const subtasksHeader = document.getElementById('tdSubtasksHeader');
    const subtasksList = document.getElementById('tdSubtasksList');
    subtasksList.innerHTML = '';

    if (childIds.length > 0) {
        document.getElementById('tdSubtasksCount').textContent = '0/' + childIds.length;
        subtasksHeader.style.display = 'flex';
        childIds.forEach(function (childId) {
            const childRow = document.querySelector('.task-row[data-id="' + childId + '"]');
            if (!childRow) return;
            const item = document.createElement('div');
            item.className = 'td-subtask-item';
            item.innerHTML = '<span class="radio-check" style="width:16px;height:16px;"></span>' +
                '<span class="td-subtask-item-title">' + childRow.dataset.title + '</span>';
            item.onclick = function () { openTaskDetail(childRow); };
            subtasksList.appendChild(item);
        });
    } else {
        subtasksHeader.style.display = 'none';
    }

    // Wire the "Add sub-task" form to save under this task
    document.getElementById('subtaskParentIdInput').value = currentTaskId;

    // Reset sub-task form
    hideSubtaskForm();

    // Render this task's comments (client-side only, resets on page reload)
    clearPendingCommentFile();
    renderComments();

    document.getElementById('taskDetailModal').style.display = 'flex';
}

/* Task popup "..." menu */
function toggleTdMoreMenu(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('tdMoreMenu').classList.toggle('show');
}

function duplicateCurrentTask() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    document.getElementById('duplicateTaskIdInput').value = currentTaskId;
    document.getElementById('duplicateTaskForm').submit();
}

function addExtension() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    // Note: this is a placeholder. The real Todoist links to its browser extension;
    // this clone doesn't have one, so there's nothing real to link to here.
    alert("This clone doesn't have a browser extension yet - in the real Todoist this opens the extension install page.");
}

function copyTaskLink() {
    const url = window.location.origin + window.location.pathname + '?project=<?= (int)$active_project_id ?>&task=' + currentTaskId;
    navigator.clipboard.writeText(url);
    document.getElementById('tdMoreMenu').classList.remove('show');
    alert('Link copied to clipboard!');
}

function addCommentsViaEmail() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    // Note: this is a display-only demo address. Turning it into a real inbox that
    // creates comments from incoming emails would need a mail-receiving service
    // (e.g. a webhook from an email provider) wired up on the backend.
    alert('Demo only: emailing task-' + currentTaskId + '@yourdomain.example would post a comment here once a real inbound-email backend is connected.');
}

function viewActivity() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    // Note: there's no activity_log table yet, so this is a placeholder.
    // A real version would need a table that records who changed what and when.
    alert('Activity log isn\'t tracked yet - this would need an activity_log table to record task changes over time.');
}

function printTask() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    window.print();
}

function deleteCurrentTask() {
    document.getElementById('tdMoreMenu').classList.remove('show');
    if (!confirm('Delete this task? This cannot be undone, and any sub-tasks will be deleted too.')) return;
    document.getElementById('deleteTaskIdInput').value = currentTaskId;
    document.getElementById('deleteTaskForm').submit();
}

/* Task attachment: edit/replace/remove (persists to the database) */
function triggerTdAttachmentReplace() {
    document.getElementById('tdAttachmentFileInput').click();
}

function removeTdAttachment() {
    if (!confirm('Remove this attachment?')) return;
    document.getElementById('tdAttachmentRemoveForm').submit();
}

function openParentTask() {
    const parentId = document.querySelector('.task-row[data-id="' + currentTaskId + '"]')?.dataset.parentId;
    if (!parentId) return;
    const parentRow = document.querySelector('.task-row[data-id="' + parentId + '"]');
    if (parentRow) openTaskDetail(parentRow);
}

function toggleTaskChildren(id, e) {
    e.stopPropagation();
    const wrapper = document.getElementById('children-' + id);
    if (!wrapper) return;
    const collapsed = wrapper.style.display === 'none';
    wrapper.style.display = collapsed ? 'block' : 'none';
    const chevron = document.querySelector('.task-row[data-id="' + id + '"] .task-chevron');
    if (chevron) chevron.textContent = collapsed ? '⌄' : '›';
}

/* Sub-task inline form */
function showSubtaskForm() {
    document.getElementById('btnShowSubtask').style.display = 'none';
    document.getElementById('subtaskCard').style.display = 'block';
    document.getElementById('subtaskTitleInput').focus();
}

function hideSubtaskForm() {
    document.getElementById('subtaskCard').style.display = 'none';
    document.getElementById('btnShowSubtask').style.display = 'inline-block';
    document.getElementById('subtaskTitleInput').value = '';
    document.getElementById('subtaskDateText').textContent = 'Date';
    document.getElementById('subtaskReminderText').textContent = 'Reminders';
    document.getElementById('subtaskReminderInput').value = '';
    document.getElementById('subtaskInputHours').value = '';
    document.getElementById('subtaskInputMinutes').value = '';
    document.getElementById('subtaskDueDateInput').value = new Date().toISOString().slice(0, 10);
    document.getElementById('subtaskAttachmentLabel').textContent = 'Attachment';
    document.getElementById('subtaskFileInput').value = '';
}

function toggleSubtaskDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('subtaskDateDropdown').style.display = 'block';
}

function selectSubtaskQuickDate(label, dateValue) {
    document.getElementById('subtaskDateText').textContent = label;
    document.getElementById('subtaskDueDateInput').value = dateValue;
    document.getElementById('subtaskDateDropdown').style.display = 'none';
}

function toggleSubtaskReminderPicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('subtaskReminderDropdown').style.display = 'block';
}

function saveSubtaskReminder() {
    const hrs = parseInt(document.getElementById('subtaskInputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('subtaskInputMinutes').value || "0", 10);
    let parts = [];
    if (hrs > 0) parts.push(`${hrs} hrs`);
    if (mins > 0) parts.push(`${mins} mins`);
    const result = parts.join(" ");
    document.getElementById('subtaskReminderText').textContent = result || 'Reminders';
    document.getElementById('subtaskReminderInput').value = result;
    document.getElementById('subtaskReminderDropdown').style.display = 'none';
}

/* Comments (client-side only for now — see note below) */
let pendingCommentFileName = null;

function handleCommentFile(input) {
    if (input.files && input.files[0]) {
        pendingCommentFileName = input.files[0].name;
        document.getElementById('commentPendingFileName').textContent = pendingCommentFileName;
        document.getElementById('commentPendingFile').style.display = 'flex';
    }
}

function clearPendingCommentFile() {
    pendingCommentFileName = null;
    document.getElementById('commentFileInput').value = '';
    document.getElementById('commentPendingFile').style.display = 'none';
}

function renderComments() {
    const list = document.getElementById('commentsList');
    list.innerHTML = '';
    const items = commentsStore[currentTaskId] || [];
    items.forEach((c, idx) => list.appendChild(buildCommentEl(c, idx)));
    document.getElementById('commentsCount').textContent = items.length;
}

function buildCommentEl(c, idx) {
    const wrap = document.createElement('div');
    wrap.className = 'td-comment-item';
    const fileChip = c.file ? ('<div class="td-comment-file-chip">📎 ' + c.file + '</div>') : '';
    wrap.innerHTML = `
        <span class="avatar" style="width:26px;height:26px;font-size:12px;">${window.currentUserInitial}</span>
        <div class="td-comment-body">
            <div class="td-comment-meta">
                <strong>${window.currentUserName}</strong>
                <span class="td-comment-time">${c.time}</span>
                <span class="td-comment-menu-trigger" onclick="toggleCommentMenu(event, ${idx})">•••</span>
                <div class="td-comment-menu" id="commentMenu${idx}">
                    <div class="dropdown-item" onclick="editComment(${idx})">✏️ Edit</div>
                    <div class="dropdown-item" onclick="copyCommentText(${idx})">📋 Copy text</div>
                    <div class="dropdown-item" onclick="copyCommentLink(${idx})">🔗 Copy link to comment</div>
                    <div class="dropdown-item" style="color:#dc4c3e;" onclick="deleteComment(${idx})">🗑️ Delete</div>
                </div>
            </div>
            <div class="td-comment-text" id="commentText${idx}">${c.text}</div>
            ${fileChip}
        </div>
    `;
    return wrap;
}

function submitComment() {
    const input = document.getElementById('commentInput');
    const text = input.value.trim();
    if (!text && !pendingCommentFileName) return;
    if (!commentsStore[currentTaskId]) commentsStore[currentTaskId] = [];
    commentsStore[currentTaskId].push({
        text: text,
        time: 'Today ' + new Date().toTimeString().slice(0, 5),
        file: pendingCommentFileName
    });
    input.value = '';
    clearPendingCommentFile();
    renderComments();
}

function toggleCommentMenu(e, idx) {
    e.stopPropagation();
    document.querySelectorAll('.td-comment-menu.show').forEach(m => m.classList.remove('show'));
    document.getElementById('commentMenu' + idx).classList.toggle('show');
}

function editComment(idx) {
    const items = commentsStore[currentTaskId] || [];
    const newText = prompt('Edit comment', items[idx].text);
    if (newText !== null && newText.trim() !== '') {
        items[idx].text = newText.trim();
        renderComments();
    }
}

function copyCommentText(idx) {
    const items = commentsStore[currentTaskId] || [];
    navigator.clipboard.writeText(items[idx].text);
}

function copyCommentLink(idx) {
    navigator.clipboard.writeText(window.location.href + '#comment-' + idx);
}

function deleteComment(idx) {
    commentsStore[currentTaskId].splice(idx, 1);
    renderComments();
}

function toggleComments() {
    const list = document.getElementById('commentsList');
    const chevron = document.getElementById('commentsChevron');
    const collapsed = list.style.display === 'none';
    list.style.display = collapsed ? 'block' : 'none';
    chevron.textContent = collapsed ? '⌄' : '›';
}

/* Sidebar: Date picker */
function toggleTdDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('tdDateDropdown').style.display = 'block';
}

function selectTdQuickDate(label, dateValue) {
    document.getElementById('tdDate').textContent = label;
    document.getElementById('tdDateDropdown').style.display = 'none';
}

/* Sidebar: Reminders picker */
function toggleTdReminderPicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    document.getElementById('tdReminderDropdown').style.display = 'block';
}

function saveTdReminder() {
    const hrs = parseInt(document.getElementById('tdInputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('tdInputMinutes').value || "0", 10);
    let parts = [];
    if (hrs > 0) parts.push(`${hrs} hrs`);
    if (mins > 0) parts.push(`${mins} mins`);
    document.getElementById('tdReminder').textContent = parts.length ? ('⏱️ ' + parts.join(" ")) : '+ Add reminder';
    document.getElementById('tdReminderDropdown').style.display = 'none';
}

/* Task Modal Functions */
function openModal(id) {
    document.getElementById(id).style.display = 'flex';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
    closeAllDropdowns();
}

function closeAllDropdowns() {
    if (document.getElementById('datePickerDropdown')) document.getElementById('datePickerDropdown').style.display = 'none';
    if (document.getElementById('reminderPickerDropdown')) document.getElementById('reminderPickerDropdown').style.display = 'none';
    if (document.getElementById('inlineDatePickerDropdown')) document.getElementById('inlineDatePickerDropdown').style.display = 'none';
    if (document.getElementById('inlineReminderPickerDropdown')) document.getElementById('inlineReminderPickerDropdown').style.display = 'none';
    if (document.getElementById('tdDateDropdown')) document.getElementById('tdDateDropdown').style.display = 'none';
    if (document.getElementById('tdReminderDropdown')) document.getElementById('tdReminderDropdown').style.display = 'none';
    if (document.getElementById('subtaskDateDropdown')) document.getElementById('subtaskDateDropdown').style.display = 'none';
    if (document.getElementById('subtaskReminderDropdown')) document.getElementById('subtaskReminderDropdown').style.display = 'none';
    document.querySelectorAll('.td-comment-menu.show').forEach(m => m.classList.remove('show'));
    if (document.getElementById('tdMoreMenu')) document.getElementById('tdMoreMenu').classList.remove('show');
}

/* Inline Handlers */
function toggleInlineDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    const dropdown = document.getElementById('inlineDatePickerDropdown');
    dropdown.style.display = 'block';
}

function selectInlineQuickDate(label, dateValue) {
    document.getElementById('inlineSelectedDateText').textContent = label;
    document.getElementById('inlineDueDateInput').value = dateValue;
    document.getElementById('inlineDatePickerDropdown').style.display = 'none';
}

function selectInlineCustomDate(dateValue) {
    if (dateValue) {
        document.getElementById('inlineSelectedDateText').textContent = dateValue;
        document.getElementById('inlineDueDateInput').value = dateValue;
        document.getElementById('inlineDatePickerDropdown').style.display = 'none';
    }
}

function triggerInlineFileInput() {
    document.getElementById('inlineFileInput').click();
}

function updateInlineFileName(input) {
    if (input.files && input.files[0]) {
        document.getElementById('inlineAttachmentLabel').textContent = input.files[0].name;
    }
}

function triggerSubtaskFileInput() {
    document.getElementById('subtaskFileInput').click();
}

function updateSubtaskFileName(input) {
    if (input.files && input.files[0]) {
        document.getElementById('subtaskAttachmentLabel').textContent = input.files[0].name;
    }
}

function toggleInlineReminderPicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    const dropdown = document.getElementById('inlineReminderPickerDropdown');
    dropdown.style.display = 'block';
}

function saveInlineReminder() {
    const hrs = parseInt(document.getElementById('inlineInputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('inlineInputMinutes').value || "0", 10);

    let durationParts = [];
    if (hrs > 0) durationParts.push(`${hrs} hrs`);
    if (mins > 0) durationParts.push(`${mins} mins`);

    const result = durationParts.join(" ");

    if (result !== "") {
        document.getElementById('inlineReminderInput').value = result;
        document.getElementById('inlineSelectedReminderText').textContent = result;
    } else {
        document.getElementById('inlineReminderInput').value = "";
        document.getElementById('inlineSelectedReminderText').textContent = "Reminders";
    }

    document.getElementById('inlineReminderPickerDropdown').style.display = 'none';
}

/* Modal Handlers */
function toggleDatePicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    const dropdown = document.getElementById('datePickerDropdown');
    dropdown.style.display = 'block';
}

function selectQuickDate(label, dateValue) {
    document.getElementById('selectedDateText').textContent = label;
    document.getElementById('dueDateInput').value = dateValue;
    document.getElementById('datePickerDropdown').style.display = 'none';
}

function selectCustomDate(dateValue) {
    if (dateValue) {
        document.getElementById('selectedDateText').textContent = dateValue;
        document.getElementById('dueDateInput').value = dateValue;
        document.getElementById('datePickerDropdown').style.display = 'none';
    }
}

function triggerFileInput() {
    document.getElementById('modalFileInput').click();
}

function updateFileName(input) {
    if (input.files && input.files[0]) {
        document.getElementById('attachmentLabel').textContent = input.files[0].name;
    }
}

function toggleReminderPicker(e) {
    e.stopPropagation();
    closeAllDropdowns();
    const dropdown = document.getElementById('reminderPickerDropdown');
    dropdown.style.display = 'block';
}

function saveReminder() {
    const hrs = parseInt(document.getElementById('inputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('inputMinutes').value || "0", 10);

    let durationParts = [];
    if (hrs > 0) durationParts.push(`${hrs} hrs`);
    if (mins > 0) durationParts.push(`${mins} mins`);

    const result = durationParts.join(" ");

    if (result !== "") {
        document.getElementById('reminderTimeInput').value = result;
        document.getElementById('selectedReminderText').textContent = result;
    } else {
        document.getElementById('reminderTimeInput').value = "";
        document.getElementById('selectedReminderText').textContent = "Reminders";
    }

    document.getElementById('reminderPickerDropdown').style.display = 'none';
}

/* Global Listener to dismiss popups without closing when typing in inputs */
window.addEventListener('click', function(e) {
    if (e.target.closest('.reminder-trigger-wrapper') || 
        e.target.closest('.date-picker-wrapper') || 
        e.target.closest('.user-info')) {
        return;
    }
    
    closeAllDropdowns();
    const accountDropdown = document.getElementById('accountDropdown');
    if (accountDropdown) {
        accountDropdown.classList.remove('show');
    }
});

<?php if ($active_task_id): ?>
/* Reopen this task's popup after redirecting back from an add-task/sub-task form */
window.addEventListener('DOMContentLoaded', function () {
    const row = document.querySelector('.task-row[data-id="<?= (int)$active_task_id ?>"]');
    if (row) openTaskDetail(row);
});
<?php endif; ?>
</script>
</body>
</html>