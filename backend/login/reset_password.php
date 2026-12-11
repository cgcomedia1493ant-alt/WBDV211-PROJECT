<?php
session_start();

require_once __DIR__ . '/database.php';

$error_message = '';

if (empty($_SESSION['password_reset']) || !is_array($_SESSION['password_reset'])) {
    header("Location: forgot_password.php");
    exit();
}

$reset_data = $_SESSION['password_reset'];
$target_email = $reset_data['email'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code_input = trim($_POST['reset_code'] ?? '');
    $new_password = trim($_POST['new_password'] ?? '');
    $confirm_password = trim($_POST['confirm_password'] ?? '');

    if (time() > ($reset_data['expires_at'] ?? 0)) {
        unset($_SESSION['password_reset']);
        $error_message = 'Your reset code has expired. Please request a new code.';
    } elseif (($reset_data['attempts'] ?? 0) >= 5) {
        unset($_SESSION['password_reset']);
        $error_message = 'Too many invalid attempts. Please request a new reset code.';
    } elseif (empty($code_input) || empty($new_password) || empty($confirm_password)) {
        $error_message = 'Please fill out all required fields.';
    } elseif ($new_password !== $confirm_password) {
        $error_message = 'New passwords do not match. Please verify.';
    } elseif (strlen($new_password) < 6) {
        $error_message = 'Password must be at least 6 characters long.';
    } elseif (!hash_equals((string) ($reset_data['code'] ?? ''), $code_input)) {
        $_SESSION['password_reset']['attempts'] = ($reset_data['attempts'] ?? 0) + 1;
        $error_message = 'Invalid reset code. Please check your email and try again.';
    } else {
        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        $user_id = (int) ($reset_data['user_id'] ?? 0);

        $update_stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
        $update_stmt->bind_param("si", $hashed_password, $user_id);

        if ($update_stmt->execute()) {
            $update_stmt->close();
            unset($_SESSION['password_reset']);
            $_SESSION['reset_success_message'] = 'Your password has been updated. You can now sign in.';
            header("Location: login.php");
            exit();
        } else {
            $update_stmt->close();
            $error_message = 'Unable to update your password right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- iPhone viewport-fit support -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Reset Password - OLFU Lost &amp; Found</title>
    <link rel="stylesheet" href="../../frontend/css/login.css?v=8">
    <style>
        /* Emerald campus background with safe-area padding for iPhone */
        body {
            background-color: #002e17;
            background-image: linear-gradient(135deg, rgba(0, 77, 38, 0.85) 0%, rgba(0, 46, 23, 0.92) 100%),
                              url('../../frontend/assets/images/OLFU Front.png');
            background-position: center center;
            background-size: cover;
            background-repeat: no-repeat;
            background-attachment: fixed;
            min-height: 100vh;
            min-height: 100dvh;
            padding: calc(1rem + env(safe-area-inset-top)) 1rem calc(1rem + env(safe-area-inset-bottom));
        }

        .login-card {
            padding: 1.75rem 1.5rem;
            width: 100%;
        }

        /* 16px input font-size prevents iOS Safari auto-zoom on focus */
        .login-card input {
            font-size: 16px;
        }

        @media screen and (max-width: 480px) {
            .login-card {
                padding: 1.5rem 1.15rem;
                border-radius: 16px;
            }
        }
    </style>
</head>
<body>

    <div class="ambient-orb orb-1"></div>
    <div class="ambient-orb orb-2"></div>

    <main class="login-card">
        <div class="logo-badge">
            <img src="../../frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal">
        </div>
        <h1 class="login-title">Reset Password</h1>
        <p class="login-sub">
            Code sent to <?php echo htmlspecialchars($target_email); ?>
        </p>

        <?php if (!empty($error_message)): ?>
            <div class="error-banner">
                <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <form class="login-form" method="POST" action="">
            <div class="form-group">
                <label>6-Digit Reset Code</label>
                <div class="input-wrapper">
                    <span class="input-icon">🔑</span>
                    <input 
                        type="text" 
                        name="reset_code" 
                        placeholder="Enter 6-digit code" 
                        maxlength="6"
                        inputmode="numeric"
                        required>
                </div>
            </div>

            <div class="form-group">
                <label>New Password</label>
                <div class="input-wrapper">
                    <span class="input-icon">🔒</span>
                    <input 
                        type="password" 
                        name="new_password" 
                        placeholder="••••••••" 
                        autocomplete="new-password"
                        required>
                </div>
            </div>

            <div class="form-group">
                <label>Confirm New Password</label>
                <div class="input-wrapper">
                    <span class="input-icon">🛡️</span>
                    <input 
                        type="password" 
                        name="confirm_password" 
                        placeholder="••••••••" 
                        autocomplete="new-password"
                        required>
                </div>
            </div>

            <button type="submit" class="btn-signin">Update Password</button>
        </form>

        <div class="login-footer-links">
            Didn't receive the code? <a href="forgot_password.php" style="color: var(--olfu-green); font-weight: 700;">Resend code</a>
            <br style="margin-bottom: 0.5rem;">
            <a href="login.php" style="margin-top: 0.4rem;">&larr; Back to Sign In</a>
        </div>
    </main>

</body>
</html>