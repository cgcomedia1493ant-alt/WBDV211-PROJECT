<?php
session_start();

require_once __DIR__ . '/database.php';
require_once dirname(__DIR__) . '/mailer.php';

date_default_timezone_set('Asia/Manila');

$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));

    if (empty($email)) {
        $error_message = 'Please enter your institutional FATIMA email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = 'Please enter a valid email address.';
    } elseif (!preg_match('/^[a-zA-Z0-9._%+-]+@(student\.)?fatima\.edu\.ph$/', $email)) {
        $error_message = 'Please use a valid institutional OLFU email address.';
    } else {
        $stmt = $conn->prepare("SELECT id, fullname, email FROM users WHERE email = ? LIMIT 1");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        if ($user) {
            $reset_code = (string) random_int(100000, 999999);
            $date_formatted = date('F d, Y');
            $time_formatted = date('h:i A');
            $expires_at = time() + (15 * 60);

            $_SESSION['password_reset'] = [
                'user_id'    => (int) $user['id'],
                'email'      => $user['email'],
                'code'       => $reset_code,
                'expires_at' => $expires_at,
                'attempts'   => 0
            ];

            $recipient_name = !empty($user['fullname'])
                ? $user['fullname']
                : (strstr($user['email'], '@', true) ?: 'Student');

            $safeCode = htmlspecialchars($reset_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeDate = htmlspecialchars($date_formatted, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeTime = htmlspecialchars($time_formatted, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            $emailBody = "
                We received a password reset request for your OLFU Lost &amp; Found account on <strong>{$safeDate}</strong> at <strong>{$safeTime}</strong>.<br><br>
                <strong>Your 6-Digit Reset Code:</strong><br>
                <div style='font-size:26px;font-weight:800;letter-spacing:6px;color:#005a36;background:#f0fdf4;border:1px dashed #86efac;padding:10px 14px;border-radius:8px;display:inline-block;margin:8px 0;'>{$safeCode}</div><br>
                <strong>Date Requested:</strong> {$safeDate}<br>
                <strong>Time Requested:</strong> {$safeTime}<br>
                <strong>Expiration:</strong> Valid for 15 minutes<br><br>
                If you did not request this password reset, please ignore this email or contact the Campus Security Desk.
            ";

            $mail_sent = sendClaimUpdateEmail(
                $user['email'],
                $recipient_name,
                'Account Security',
                'Password Reset Code',
                $emailBody
            );

            if ($mail_sent) {
                header("Location: reset_password.php");
                exit();
            } else {
                $error_message = 'Unable to send the reset code email right now. Please try again later.';
            }
        } else {
            $error_message = 'No account found with that institutional email address.';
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
    <title>Forgot Password - OLFU Lost &amp; Found</title>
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
        <h1 class="login-title">Forgot Password</h1>
        <p class="login-sub">Our Lady of Fatima University • Antipolo Campus</p>

        <?php if (!empty($error_message)): ?>
            <div class="error-banner">
                <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <form class="login-form" method="POST" action="">
            <div class="form-group">
                <label>FATIMA Account</label>
                <div class="input-wrapper">
                    <span class="input-icon">✉️</span>
                    <input 
                        type="email" 
                        name="email" 
                        placeholder="student@fatima.edu.ph" 
                        autocomplete="email"
                        required>
                </div>
            </div>

            <button type="submit" class="btn-signin">Send Reset Code</button>
        </form>

        <div class="login-footer-links">
            Remembered your password? <a href="login.php" style="color: var(--olfu-green); font-weight: 700;">Sign in here</a>
            <br style="margin-bottom: 0.5rem;">
            <a href="../../index.php" style="margin-top: 0.4rem;">&larr; Return to Home Feed</a>
        </div>
    </main>

</body>
</html>