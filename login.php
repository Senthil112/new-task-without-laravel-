<?php
// Make sure the session actually persists. If db.php already calls session_start(),
// this is a harmless no-op; if it doesn't, this was likely why logins weren't "sticking".
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'db.php';

$error = '';

// ---------------------------------------------------------------------
// NOTE ON "Continue with Google / Facebook / Apple":
// These are DEMO logins, not real OAuth. Wiring up genuine "Sign in with
// Google/Facebook/Apple" requires registering an app with each provider,
// getting a Client ID/Secret, and configuring approved redirect URLs -
// none of which exist here. Each button below just logs into (or creates)
// a fixed demo account, the same way the Google button already did.
// ---------------------------------------------------------------------

function demoSocialLogin(PDO $pdo, string $email, string $name) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $stmtInsert = $pdo->prepare("INSERT INTO users (name, email, password) VALUES (?, ?, ?)");
        $stmtInsert->execute([$name, $email, password_hash('123456', PASSWORD_DEFAULT)]);
        $userId = $pdo->lastInsertId();
    } else {
        $userId = $user['id'];
        $name = $user['name'] ?? $name;
    }

    $_SESSION['user_id'] = $userId;
    $_SESSION['user_name'] = $name;
}

// Quick handlers for the demo social logins
if (isset($_GET['action']) && in_array($_GET['action'], ['google_login', 'facebook_login', 'apple_login'], true)) {
    try {
        switch ($_GET['action']) {
            case 'google_login':
                demoSocialLogin($pdo, 'senthilktr@gmail.com', 'Senthilktr');
                break;
            case 'facebook_login':
                demoSocialLogin($pdo, 'demo.facebook@todoist.local', 'Facebook Demo User');
                break;
            case 'apple_login':
                demoSocialLogin($pdo, 'demo.apple@todoist.local', 'Apple Demo User');
                break;
        }
        header("Location: index.php");
        exit;
    } catch (PDOException $e) {
        $error = "Couldn't log in right now - please try again. (" . htmlspecialchars($e->getMessage()) . ")";
    }
}

// Form Submission Handler
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (!empty($email) && !empty($password)) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            // If user doesn't exist, create automatically for quick testing
            if (!$user) {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $userName = explode('@', $email)[0];
                $stmtInsert = $pdo->prepare("INSERT INTO users (name, email, password) VALUES (?, ?, ?)");
                $stmtInsert->execute([$userName, $email, $hashedPassword]);

                $_SESSION['user_id'] = $pdo->lastInsertId();
                $_SESSION['user_name'] = $userName;

                header("Location: index.php");
                exit;
            }

            // Validate password (supports hashed or plain text stored in database)
            if (password_verify($password, $user['password']) || $password === $user['password']) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_name'] = $user['name'] ?? 'User';

                header("Location: index.php");
                exit;
            } else {
                $error = "Invalid email or password.";
            }
        } catch (PDOException $e) {
            $error = "Something went wrong logging in - please try again. (" . htmlspecialchars($e->getMessage()) . ")";
        }
    } else {
        $error = "Please fill in all fields.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Todoist</title>
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
        }

        body {
            background-color: #ffffff;
            color: #202020;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 20px;
        }

        .login-card {
            width: 100%;
            max-width: 400px;
            padding: 40px 30px;
        }

        .brand-logo {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 700;
            font-size: 24px;
            color: #e44232;
            margin-bottom: 24px;
        }

        h1 {
            font-size: 28px;
            font-weight: 700;
            margin-bottom: 24px;
            color: #1a1a1a;
        }

        .social-buttons {
            display: flex;
            flex-direction: column;
            gap: 12px;
            margin-bottom: 24px;
        }

        .btn-social {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            width: 100%;
            padding: 10px 16px;
            background-color: #ffffff;
            border: 1px solid #ddd;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            color: #333;
            cursor: pointer;
            text-decoration: none;
            transition: background 0.2s;
        }

        .btn-social:hover {
            background-color: #f5f5f5;
        }

        .form-group {
            margin-bottom: 16px;
            text-align: left;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 6px;
            color: #444;
        }

        .form-control {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: 14px;
            outline: none;
            transition: border-color 0.2s;
        }

        .form-control:focus {
            border-color: #e44232;
        }

        .btn-submit {
            width: 100%;
            padding: 12px;
            background-color: #e44232;
            color: #ffffff;
            border: none;
            border-radius: 6px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            margin-top: 8px;
            transition: background 0.2s;
        }

        .btn-submit:hover {
            background-color: #c53727;
        }

        .error-msg {
            background-color: #fde8e8;
            color: #c53727;
            padding: 10px;
            border-radius: 6px;
            font-size: 13px;
            margin-bottom: 16px;
        }

        .forgot-link {
            display: block;
            margin-top: 16px;
            font-size: 13px;
            color: #666;
            text-decoration: underline;
        }

        .app-promo {
            margin-top: 40px;
            border-top: 1px solid #eee;
            padding-top: 20px;
            font-size: 13px;
            color: #666;
        }

        .app-promo h3 {
            font-size: 14px;
            color: #202020;
            margin-bottom: 4px;
        }
    </style>
</head>
<body>

<div class="login-card">
    <div class="brand-logo">
        <span>✓</span> todoist
    </div>

    <h1>Welcome back!</h1>

    <?php if (!empty($error)): ?>
        <div class="error-msg"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="social-buttons">
        <!-- Google demo login -->
        <a href="login.php?action=google_login" class="btn-social">
            <svg width="18" height="18" viewBox="0 0 24 24"><path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/><path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/><path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"/><path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"/></svg>
            Continue with Google
        </a>
        <!-- Facebook demo login (was a dead <button> before - now a real link) -->
        <a href="login.php?action=facebook_login" class="btn-social">
            <svg width="18" height="18" fill="#1877F2" viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
            Continue with Facebook
        </a>
        <!-- Apple demo login (was a dead <button> before - now a real link) -->
        <a href="login.php?action=apple_login" class="btn-social">
            <svg width="18" height="18" fill="#000" viewBox="0 0 24 24"><path d="M18.71 19.5c-.83 1.24-1.71 2.45-3.05 2.47-1.34.03-1.77-.79-3.29-.79-1.53 0-2 .77-3.27.82-1.31.05-2.3-1.32-3.14-2.53C4.25 17 2.94 12.45 4.7 9.39c.87-1.52 2.43-2.48 4.12-2.51 1.28-.02 2.5.87 3.29.87.78 0 2.26-1.07 3.81-.91.65.03 2.47.26 3.64 1.98-.09.06-2.17 1.28-2.15 3.81.03 3.02 2.65 4.03 2.68 4.04-.03.07-.42 1.44-1.38 2.83M15.97 6.35c.63-.76 1.06-1.82.94-2.88-.91.04-2.02.61-2.67 1.37-.58.67-1.09 1.76-.95 2.8.1.01.21.02.32.02 1.01 0 2.03-.55 2.36-1.31z"/></svg>
            Continue with Apple
        </a>
    </div>

    <form action="login.php" method="POST">
        <div class="form-group">
            <label for="email">Email</label>
            <input type="email" name="email" id="email" class="form-control" value="senthilktr@gmail.com" required>
        </div>

        <div class="form-group">
            <label for="password">Password</label>
            <input type="password" name="password" id="password" class="form-control" required autofocus>
        </div>

        <button type="submit" class="btn-submit">Log in</button>
    </form>

    <a href="#" class="forgot-link">Forgot your password?</a>

    <div class="app-promo">
        📋 <h3>Take Todoist with you</h3>
        <p>Stay organized wherever you are with our mobile apps.</p>
    </div>
</div>

</body>
</html>