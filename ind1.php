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
    
    // Process Reminder Time
    $reminder_time = !empty($_POST['reminder_time']) ? trim($_POST['reminder_time']) : null;
    if ($reminder_time !== null && !strtotime($reminder_time)) {
        $reminder_time = date('Y-m-d H:i:s', strtotime('+' . $reminder_time));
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
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment, reminder_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority, $attachmentPath, $reminder_time]);
        } catch (PDOException $e) {
            $stmt = $pdo->prepare("INSERT INTO tasks (user_id, project_id, title, description, due_date, priority, attachment) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$user_id, $project_id, $title, $description, $due_date, $priority, $attachmentPath]);
        }
    }

    header("Location: index.php?project=" . $project_id);
    exit;
}

// 5. FETCH PROJECTS & TASKS
$stmtProjects = $pdo->prepare("SELECT * FROM projects WHERE user_id = ? ORDER BY id ASC");
$stmtProjects->execute([$user_id]);
$all_projects = $stmtProjects->fetchAll(PDO::FETCH_ASSOC);

if ($active_project_id) {
    $stmtTasks = $pdo->prepare("SELECT * FROM tasks WHERE user_id = ? AND project_id = ? ORDER BY id DESC");
    $stmtTasks->execute([$user_id, $active_project_id]);
    $tasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);

    $stmtCurrentProject = $pdo->prepare("SELECT name FROM projects WHERE id = ?");
    $stmtCurrentProject->execute([$active_project_id]);
    $page_title = $stmtCurrentProject->fetchColumn() ?: 'Project';
} else {
    $stmtTasks = $pdo->prepare("SELECT * FROM tasks WHERE user_id = ? AND due_date = ? ORDER BY id DESC");
    $stmtTasks->execute([$user_id, date('Y-m-d')]);
    $tasks = $stmtTasks->fetchAll(PDO::FETCH_ASSOC);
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

        .dropdown-menu { display: none; position: absolute; top: 100%; right: 8px; background: #fff; border: 1px solid #e5e5e5; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.15); width: 180px; z-index: 100; padding: 4px 0; }
        .dropdown-menu.show { display: block; }
        .dropdown-item { display: flex; align-items: center; gap: 8px; padding: 8px 12px; font-size: 13px; color: #333; text-decoration: none; cursor: pointer; }
        .dropdown-item:hover { background: #f5f5f5; }

        /* USER ACCOUNT DROPDOWN STYLES */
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

    <!-- MAIN CONTENT -->
    <main class="main-content">
        <div class="content-wrapper" style="padding-top: 20px;">
            <div class="task-count-subtitle">✓ <?= count($tasks) ?> tasks</div>

            <div class="task-container">
                <?php foreach ($tasks as $task): ?>
                    <div class="task-row">
                        <span class="radio-check"></span>
                        <div class="task-body">
                            <div class="task-text"><?= htmlspecialchars($task['title']) ?></div>
                            <?php if (!empty($task['description'])): ?>
                                <div class="task-desc"><?= htmlspecialchars($task['description']) ?></div>
                            <?php endif; ?>
                            
                            <?php if (!empty($task['reminder_time']) && $task['reminder_time'] !== '0000-00-00 00:00:00'): ?>
                                <div class="task-reminder-badge">
                                    ⏱️ <?= htmlspecialchars($task['reminder_time']) ?>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($task['attachment'])): ?>
                                <div class="task-attachment">
                                    <a href="<?= htmlspecialchars($task['attachment']) ?>" target="_blank" class="attachment-link">
                                        📎 Attachment (<?= htmlspecialchars(basename($task['attachment'])) ?>)
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="task-right-meta"><?= htmlspecialchars($task['due_date']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- INLINE ADD TASK CARD -->
            <form action="index.php<?= $active_project_id ? '?project=' . htmlspecialchars($active_project_id) : '' ?>" method="POST" enctype="multipart/form-data" class="inline-add-task-card">
                <input type="hidden" name="action" value="add_task">
                <input type="hidden" name="project_id" value="<?= htmlspecialchars($active_project_id ?? '') ?>">

                <input type="text" name="title" class="inline-input" placeholder="Task name" required>
                <input type="text" name="description" class="inline-input-sub" placeholder="Description">

                <div class="inline-actions">
                    <input type="file" name="attachment" class="file-inline-input">
                    <input type="date" name="due_date" value="<?= date('Y-m-d') ?>">
                    <select name="priority">
                        <option value="4">Priority 4</option>
                        <option value="3">Priority 3</option>
                        <option value="2">Priority 2</option>
                        <option value="1">Priority 1</option>
                    </select>
                    <button type="submit" class="btn-red-submit">Add task</button>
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

<!-- ADD TASK MODAL -->
<div id="addTaskModal" class="modal">
    <div class="modal-card">
        <form action="index.php<?= $active_project_id ? '?project=' . htmlspecialchars($active_project_id) : '' ?>" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add_task">
            <input type="hidden" name="reminder_time" id="reminderTimeInput" value="">
            <input type="hidden" name="due_date" id="dueDateInput" value="<?= date('Y-m-d') ?>">
            
            <input type="text" name="title" class="modal-title-input" placeholder="Task name" required autofocus>
            <input type="text" name="description" class="modal-desc-input" placeholder="Description">

            <div class="chip-row">
                <!-- Date Picker Wrapper -->
                <div class="date-picker-wrapper">
                    <button type="button" class="btn-chip" id="datePickerBtn" onclick="toggleDatePicker(event)">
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
                        <div class="date-custom-picker">
                            <label>Pick date:</label>
                            <input type="date" id="customDateInput" onchange="selectCustomDate(this.value)">
                        </div>
                    </div>
                </div>

                <!-- Attachment Wrapper -->
                <div class="attachment-wrapper">
                    <button type="button" class="btn-chip" onclick="triggerFileInput()">
                        📎 <span id="attachmentLabel">Attachment</span>
                    </button>
                    <input type="file" name="attachment" id="modalFileInput" style="display: none;" onchange="updateFileName(this)">
                </div>

                <!-- Priority Selector -->
                <div class="priority-wrapper">
                    <select name="priority" class="btn-chip select-chip">
                        <option value="4">🚩 Priority 4</option>
                        <option value="3">🚩 Priority 3</option>
                        <option value="2">🚩 Priority 2</option>
                        <option value="1">🚩 Priority 1</option>
                    </select>
                </div>
                
                <!-- Duration Trigger Wrapper -->
                <div class="reminder-trigger-wrapper">
                    <button type="button" class="btn-chip" onclick="toggleReminderPicker(event)">
                        ⏱️ <span id="selectedReminderText">Duration</span>
                    </button>

                    <div id="reminderPickerDropdown" class="reminder-dropdown-card">
                        <div class="time-section-label">Duration</div>
                        
                        <div class="time-picker-row">
                            <div class="custom-input-wrapper">
                                <input type="number" id="inputHours" class="select-box duration-input" placeholder="0" min="0" max="99" oninput="updateDurationPreview()">
                                <span class="unit-label">hours</span>
                            </div>

                            <span class="time-colon">:</span>

                            <div class="custom-input-wrapper">
                                <input type="number" id="inputMinutes" class="select-box duration-input" placeholder="0" min="0" max="59" oninput="updateDurationPreview()">
                                <span class="unit-label">mins</span>
                            </div>
                        </div>

                        <p class="reminder-info-text" id="durationPreviewText">
                            Type the duration for this task.
                        </p>

                        <div class="reminder-card-footer">
                            <button type="button" class="btn-help-circle">?</button>
                            <button type="button" class="btn-red-submit" onclick="saveReminder()">Add duration</button>
                        </div>
                    </div>
                </div>

                <button type="button" class="btn-chip">•••</button>
            </div>

            <!-- Footer Section -->
            <div class="modal-footer-row">
                <div class="project-selector">
                    <span class="folder-icon">📥</span>
                    <select name="project_id" class="inline-project-select">
                        <?php foreach ($all_projects as $p): ?>
                            <option value="<?= $p['id'] ?>" <?= $active_project_id == $p['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="footer-buttons">
                    <button type="button" class="btn-cancel" onclick="closeModal('addTaskModal')">Cancel</button>
                    <button type="submit" class="btn-red-submit">Add task</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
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
}

/* Date Functions */
function toggleDatePicker(e) {
    e.stopPropagation();
    const dropdown = document.getElementById('datePickerDropdown');
    dropdown.style.display = dropdown.style.display === 'block' ? 'none' : 'block';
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

/* Attachment Functions */
function triggerFileInput() {
    document.getElementById('modalFileInput').click();
}

function updateFileName(input) {
    if (input.files && input.files[0]) {
        document.getElementById('attachmentLabel').textContent = input.files[0].name;
    }
}

/* Duration Functions */
function toggleReminderPicker(e) {
    e.stopPropagation();
    const dropdown = document.getElementById('reminderPickerDropdown');
    dropdown.style.display = dropdown.style.display === 'block' ? 'none' : 'block';
}

function updateDurationPreview() {
    const hrs = parseInt(document.getElementById('inputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('inputMinutes').value || "0", 10);
    const preview = document.getElementById('durationPreviewText');

    if (hrs === 0 && mins === 0) {
        preview.textContent = "Type the duration for this task.";
        return;
    }

    let text = "";
    if (hrs > 0) text += `${hrs} ${hrs === 1 ? 'hour' : 'hours'} `;
    if (mins > 0) text += `${mins} mins`;

    preview.textContent = `Set duration to: ${text.trim()}`;
}

function saveReminder() {
    const hrs = parseInt(document.getElementById('inputHours').value || "0", 10);
    const mins = parseInt(document.getElementById('inputMinutes').value || "0", 10);

    if (hrs === 0 && mins === 0) {
        alert('Please enter a valid duration in hours or minutes.');
        return;
    }

    let durationString = "";
    if (hrs > 0) durationString += `${hrs} hours `;
    if (mins > 0) durationString += `${mins} minutes`;

    durationString = durationString.trim();

    document.getElementById('reminderTimeInput').value = durationString;
    document.getElementById('selectedReminderText').textContent = durationString;
    document.getElementById('reminderPickerDropdown').style.display = 'none';
}

/* Global Listener to dismiss popups */
window.addEventListener('click', function(e) {
    const reminderCard = document.getElementById('reminderPickerDropdown');
    const dateDropdown = document.getElementById('datePickerDropdown');
    const projectDropdown = document.getElementById('projectDropdown');
    const accountDropdown = document.getElementById('accountDropdown');

    if (reminderCard && !e.target.closest('.reminder-trigger-wrapper')) {
        reminderCard.style.display = 'none';
    }
    if (dateDropdown && !e.target.closest('.date-picker-wrapper')) {
        dateDropdown.style.display = 'none';
    }
    if (projectDropdown && !e.target.closest('.projects-header')) {
        projectDropdown.classList.remove('show');
    }
    if (accountDropdown && !e.target.closest('.user-info')) {
        accountDropdown.classList.remove('show');
    }
});
</script>
</body>
</html>