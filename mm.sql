<?php
require_once 'db.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email']);
    $password = trim($_POST['password']);

    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_name'] = $user['name'];
        header("Location: index.php");
        exit;
    } else {
        $error = "Invalid email or password. (Demo: senthilktr@gmail.com / 12345)";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Login - Todoist</title>
    <link rel="stylesheet" href="style.css">
</head>
<body class="login-body">
    <div class="login-split">
        <div class="login-form-container">
            <div class="brand-logo">
                <span class="logo-red">✓</span> <strong>todoist</strong>
            </div>
            <h2>Welcome back!</h2>

            <?php if ($error): ?>
                <div class="alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <div class="social-auth">
                <button class="btn-social"><span>G</span> Continue with Google</button>
                <button class="btn-social"><span>f</span> Continue with Facebook</button>
                <button class="btn-social"><span>🍎</span> Continue with Apple</button>
            </div>

            <form action="login.php" method="POST" class="auth-form">
                <label>Email</label>
                <input type="email" name="email" placeholder="Enter your email..." required value="senthilktr@gmail.com">

                <label>Password</label>
                <input type="password" name="password" placeholder="Enter your password..." required value="password123">

                <button type="submit" class="btn-login-submit">Log in</button>
            </form>
            
            <p class="auth-footer"><a href="#">Forgot your password?</a></p>
        </div>
        <div class="login-banner">
            <div class="banner-illustration">
                <span class="illus-icon">📋</span>
                <h3>Take Todoist with you</h3>
                <p>Stay organized wherever you are with our mobile apps.</p>
            </div>
        </div>
    </div>
</body>
</html>