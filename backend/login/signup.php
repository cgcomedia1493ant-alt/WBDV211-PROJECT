<?php
// Start user session
session_start();

// Connect to MySQL database and load verification email sender
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/sendRegistrationCodeEmail.php';

$error_message = '';
$success_message = '';

/**
 * Deletes expired verification records to keep the table tidy.
 */
function purge_expired_verifications(mysqli $conn): void
{
    $conn->query("DELETE FROM email_verifications WHERE expires_at < NOW()");
}

/**
 * Fetches an active pending verification record by email.
 */
function get_pending_verification(mysqli $conn, string $email): ?array
{
    if ($email === '') {
        return null;
    }

    $stmt = $conn->prepare("
        SELECT id, fullname, email, password_hash, verification_code, expires_at, attempts
        FROM email_verifications
        WHERE email = ?
        LIMIT 1
    ");
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param("s", $email);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    return is_array($row) ? $row : null;
}

/**
 * Stores or updates a 6-digit verification code in email_verifications and sends email.
 */
function issue_verification_code(
    mysqli $conn,
    string $full_name,
    string $email,
    string $plain_password,
    string &$error_message,
    string &$success_message
): bool {
    purge_expired_verifications($conn);

    $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    if (!$check_stmt) {
        $error_message = 'Registration failed. Please check database connectivity.';
        return false;
    }

    $check_stmt->bind_param("s", $email);
    $check_stmt->execute();
    $check_stmt->store_result();

    if ($check_stmt->num_rows > 0) {
        $check_stmt->close();
        $error_message = 'This institutional account is already registered. Please sign in.';
        return false;
    }
    $check_stmt->close();

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $password_hash = password_hash($plain_password, PASSWORD_DEFAULT);
    $expires_at = date('Y-m-d H:i:s', time() + (10 * 60));

    $upsert_stmt = $conn->prepare("
        INSERT INTO email_verifications (fullname, email, password_hash, verification_code, expires_at, attempts)
        VALUES (?, ?, ?, ?, ?, 0)
        ON DUPLICATE KEY UPDATE
            fullname = VALUES(fullname),
            password_hash = VALUES(password_hash),
            verification_code = VALUES(verification_code),
            expires_at = VALUES(expires_at),
            attempts = 0,
            created_at = CURRENT_TIMESTAMP
    ");

    if (!$upsert_stmt) {
        $error_message = 'Unable to save verification request. Please check database table.';
        return false;
    }

    $upsert_stmt->bind_param("sssss", $full_name, $email, $password_hash, $code, $expires_at);
    $saved = $upsert_stmt->execute();
    $upsert_stmt->close();

    if (!$saved) {
        $error_message = 'Unable to save verification request. Please try again.';
        return false;
    }

    if (!sendRegistrationCodeEmail($email, $full_name, $code)) {
        $error_message = 'Unable to send verification code. Please check your mail/SMTP settings.';
        return false;
    }

    $_SESSION['pending_verification_email'] = $email;
    $success_message = "We sent a 6-digit verification code to {$email}. Enter it below within 10 minutes.";
    return true;
}

if (isset($_GET['reset_step']) && $_GET['reset_step'] === '1') {
    $session_email = strtolower(trim((string) ($_SESSION['pending_verification_email'] ?? '')));
    if ($session_email !== '') {
        $del = $conn->prepare("DELETE FROM email_verifications WHERE email = ?");
        if ($del) {
            $del->bind_param("s", $session_email);
            $del->execute();
            $del->close();
        }
    }
    unset($_SESSION['pending_verification_email']);
    header("Location: " . strtok($_SERVER['REQUEST_URI'], '?'));
    exit();
}

$pending_email = strtolower(trim((string) ($_SESSION['pending_verification_email'] ?? '')));
$pending = get_pending_verification($conn, $pending_email);

if ($pending && strtotime((string) $pending['expires_at']) < time()) {
    $del_exp = $conn->prepare("DELETE FROM email_verifications WHERE email = ?");
    if ($del_exp) {
        $del_exp->bind_param("s", $pending_email);
        $del_exp->execute();
        $del_exp->close();
    }
    unset($_SESSION['pending_verification_email']);
    $pending = null;
}

$step = is_array($pending) ? 'verify' : 'details';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? ($step === 'verify' ? 'verify_code' : 'send_code');

    if ($action === 'send_code') {
        $full_name = trim($_POST['fullname'] ?? '');
        $email     = strtolower(trim($_POST['email'] ?? ''));
        $password  = trim($_POST['password'] ?? '');
        $confirm   = trim($_POST['confirm_password'] ?? '');

        if (empty($full_name) || empty($email) || empty($password) || empty($confirm)) {
            $error_message = 'Please fill out all required fields.';
        } elseif ($password !== $confirm) {
            $error_message = 'Passwords do not match. Please verify.';
        } elseif (!preg_match('/^[a-zA-Z0-9._%+-]+@(student\.)?fatima\.edu\.ph$/', $email)) {
            $error_message = 'Invalid institutional credentials. Please try again.';
        } else {
            if (issue_verification_code($conn, $full_name, $email, $password, $error_message, $success_message)) {
                $pending = get_pending_verification($conn, $email);
                $step = is_array($pending) ? 'verify' : 'details';
            }
        }
    } elseif ($action === 'resend_code') {
        $target_email = strtolower(trim((string) ($pending['email'] ?? $_SESSION['pending_verification_email'] ?? '')));
        $current_row  = get_pending_verification($conn, $target_email);

        if (!$current_row) {
            $error_message = 'Your verification session expired. Please enter your details again.';
            $step = 'details';
        } else {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $expires_at = date('Y-m-d H:i:s', time() + (10 * 60));

            $upd = $conn->prepare("
                UPDATE email_verifications
                SET verification_code = ?, expires_at = ?, attempts = 0, created_at = CURRENT_TIMESTAMP
                WHERE email = ?
            ");
            if ($upd) {
                $upd->bind_param("sss", $code, $expires_at, $target_email);
                $upd->execute();
                $upd->close();
            }

            if (sendRegistrationCodeEmail($target_email, (string) $current_row['fullname'], $code)) {
                $success_message = "A new 6-digit verification code was sent to {$target_email}. Valid for 10 minutes.";
                $pending = get_pending_verification($conn, $target_email);
                $step = 'verify';
            } else {
                $error_message = 'Unable to resend verification code. Please check your mail/SMTP settings.';
                $step = 'verify';
            }
        }
    } elseif ($action === 'verify_code') {
        $entered_code = trim($_POST['verification_code'] ?? '');
        $target_email = strtolower(trim((string) ($pending['email'] ?? $_SESSION['pending_verification_email'] ?? '')));
        $current_row  = get_pending_verification($conn, $target_email);

        if (!$current_row) {
            unset($_SESSION['pending_verification_email']);
            $error_message = 'Verification request not found. Please submit your registration details first.';
            $step = 'details';
        } elseif (strtotime((string) $current_row['expires_at']) < time()) {
            $del_exp = $conn->prepare("DELETE FROM email_verifications WHERE email = ?");
            if ($del_exp) {
                $del_exp->bind_param("s", $target_email);
                $del_exp->execute();
                $del_exp->close();
            }
            unset($_SESSION['pending_verification_email']);
            $pending = null;
            $step = 'details';
            $error_message = 'Verification code expired. Please enter your details to request a new code.';
        } elseif ((int) $current_row['attempts'] >= 5) {
            $del_lim = $conn->prepare("DELETE FROM email_verifications WHERE email = ?");
            if ($del_lim) {
                $del_lim->bind_param("s", $target_email);
                $del_lim->execute();
                $del_lim->close();
            }
            unset($_SESSION['pending_verification_email']);
            $pending = null;
            $step = 'details';
            $error_message = 'Too many failed attempts. Please request a new verification code.';
        } elseif (!hash_equals((string) $current_row['verification_code'], $entered_code)) {
            $inc = $conn->prepare("UPDATE email_verifications SET attempts = attempts + 1 WHERE email = ?");
            if ($inc) {
                $inc->bind_param("s", $target_email);
                $inc->execute();
                $inc->close();
            }
            $error_message = 'Invalid verification code. Please check your email and try again.';
            $pending = get_pending_verification($conn, $target_email);
            $step = 'verify';
        } else {
            $full_name     = (string) $current_row['fullname'];
            $email         = (string) $current_row['email'];
            $password_hash = (string) $current_row['password_hash'];

            $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $check_stmt->bind_param("s", $email);
            $check_stmt->execute();
            $check_stmt->store_result();

            if ($check_stmt->num_rows > 0) {
                $check_stmt->close();
                $del_done = $conn->prepare("DELETE FROM email_verifications WHERE email = ?");
                if ($del_done) {
                    $del_done->bind_param("s", $email);
                    $del_done->execute();
                    $del_done->close();
                }
                unset($_SESSION['pending_verification_email']);
                $error_message = 'This institutional account is already registered. Please sign in.';
                $step = 'details';
            } else {
                $check_stmt->close();

                $insert_stmt = $conn->prepare("INSERT INTO users (fullname, email, password) VALUES (?, ?, ?)");
                $insert_stmt->bind_param("sss", $full_name, $email, $password_hash);

                if ($insert_stmt->execute()) {
                    $new_user_id = $insert_stmt->insert_id;
                    $insert_stmt->close();

                    $del_done = $conn->prepare("DELETE FROM email_verifications WHERE email = ?");
                    if ($del_done) {
                        $del_done->bind_param("s", $email);
                        $del_done->execute();
                        $del_done->close();
                    }
                    unset($_SESSION['pending_verification_email']);

                    $_SESSION['user_id'] = $new_user_id;
                    $_SESSION['user_email'] = $email;
                    $_SESSION['user_name'] = $full_name;

                    header("Location: ../../index.php");
                    exit();
                } else {
                    $error_message = 'Registration failed. Please check database connectivity.';
                    $step = 'verify';
                }
                if ($insert_stmt) {
                    @$insert_stmt->close();
                }
            }
        }
    }
}

$prefill_fullname = htmlspecialchars($_POST['fullname'] ?? ($pending['fullname'] ?? ''), ENT_QUOTES, 'UTF-8');
$prefill_email    = htmlspecialchars($_POST['email'] ?? ($pending['email'] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- iPhone viewport-fit support -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Register Account - OLFU Lost & Found</title>
    <!-- Base login stylesheet -->
    <link rel="stylesheet" href="../../frontend/css/login.css?v=8">

    <!-- Compact Vertical Layout, Mobile Safe Area & Campus Background Overrides -->
    <style>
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

        .signup-card {
            max-width: 410px !important;
            width: 100%;
            padding: 1.7rem 1.85rem 1.4rem !important;
        }

        .signup-card .logo-badge {
            width: 52px !important;
            height: 52px !important;
            margin-bottom: 0.5rem !important;
        }

        .signup-card .logo-badge img {
            width: 38px !important;
            height: 38px !important;
        }

        .signup-card .login-title {
            font-size: 1.35rem !important;
            margin-bottom: 0.2rem !important;
        }

        .signup-card .login-sub {
            font-size: 0.78rem !important;
            margin-bottom: 1rem !important;
        }

        .signup-form {
            display: flex;
            flex-direction: column;
            gap: 0.75rem !important;
        }

        .signup-form .form-group {
            display: flex;
            flex-direction: column;
            gap: 0.25rem !important;
        }

        .signup-form .form-group label {
            font-size: 0.72rem !important;
            font-weight: 700;
            color: #334155;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* 16px input font-size prevents iOS Safari auto-zoom on focus */
        .signup-form .form-group input {
            padding: 0.68rem 0.9rem 0.68rem 2.45rem !important;
            font-size: 16px !important;
            border-radius: 9px !important;
        }

        .signup-form .input-icon {
            left: 12px !important;
            font-size: 0.88rem !important;
        }

        .signup-card .btn-signin {
            padding: 0.78rem !important;
            font-size: 0.92rem !important;
            margin-top: 0.35rem !important;
            border-radius: 9px !important;
        }

        .signup-card .login-footer-links {
            margin-top: 1rem !important;
            font-size: 0.8rem !important;
        }

        .signup-card .error-banner {
            padding: 0.55rem 0.8rem !important;
            font-size: 0.8rem !important;
            margin-bottom: 0.8rem !important;
        }

        .success-banner {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #86efac;
            padding: 0.6rem 0.85rem;
            border-radius: 9px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 0.85rem;
            line-height: 1.4;
        }

        .otp-input {
            letter-spacing: 0.35rem;
            font-weight: 700;
            text-align: center;
        }

        .secondary-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.5rem;
            margin-top: 0.4rem;
            font-size: 0.8rem;
        }

        .link-btn {
            background: none;
            border: none;
            color: var(--olfu-green);
            font-weight: 700;
            cursor: pointer;
            padding: 0;
            text-decoration: underline;
            font-size: 0.8rem;
        }

        @media screen and (max-width: 480px) {
            .signup-card {
                padding: 1.45rem 1.15rem 1.25rem !important;
                border-radius: 16px !important;
            }
        }
    </style>
</head>
<body>

    <div class="ambient-orb orb-1"></div>
    <div class="ambient-orb orb-2"></div>

    <main class="login-card signup-card">
        <div class="logo-badge">
            <img src="../../frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal">
        </div>
        <h1 class="login-title"><?php echo $step === 'verify' ? 'Verify Email' : 'Create Account'; ?></h1>
        <p class="login-sub">Our Lady of Fatima University • Antipolo Campus</p>

        <?php if (!empty($error_message)): ?>
            <div class="error-banner">
                <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($success_message)): ?>
            <div class="success-banner">
                <?php echo htmlspecialchars($success_message); ?>
            </div>
        <?php endif; ?>

        <?php if ($step === 'verify' && is_array($pending)): ?>
            <form class="signup-form" method="POST" action="">
                <input type="hidden" name="action" value="verify_code">

                <div class="form-group">
                    <label>Verification Code (6 Digits)</label>
                    <div class="input-wrapper">
                        <span class="input-icon">🔢</span>
                        <input
                            type="text"
                            name="verification_code"
                            class="otp-input"
                            placeholder="000000"
                            inputmode="numeric"
                            pattern="[0-9]{6}"
                            maxlength="6"
                            autocomplete="one-time-code"
                            required>
                    </div>
                </div>

                <button type="submit" class="btn-signin">Verify &amp; Create Account</button>

                <div class="secondary-actions">
                    <button type="submit" name="action" value="resend_code" formnovalidate class="link-btn">Resend Code</button>
                    <a href="?reset_step=1" style="color: #475569; font-weight: 600;">Change Email / Details</a>
                </div>
            </form>
        <?php else: ?>
            <form class="signup-form" method="POST" action="">
                <input type="hidden" name="action" value="send_code">

                <div class="form-group">
                    <label>Full Name</label>
                    <div class="input-wrapper">
                        <span class="input-icon">👤</span>
                        <input 
                            type="text" 
                            name="fullname" 
                            value="<?php echo $prefill_fullname; ?>"
                            placeholder="Full Name" 
                            required>
                    </div>
                </div>

                <div class="form-group">
                    <label>Institutional Account</label>
                    <div class="input-wrapper">
                        <span class="input-icon">✉️</span>
                        <input 
                            type="email" 
                            name="email" 
                            value="<?php echo $prefill_email; ?>"
                            placeholder="Institutional Account" 
                            autocomplete="email" 
                            required>
                    </div>
                </div>

                <div class="form-group">
                    <label>Password</label>
                    <div class="input-wrapper">
                        <span class="input-icon">🔒</span>
                        <input 
                            type="password" 
                            name="password" 
                            placeholder="••••••••" 
                            autocomplete="new-password" 
                            required>
                    </div>
                </div>

                <div class="form-group">
                    <label>Confirm Password</label>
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

                <button type="submit" class="btn-signin">Send Verification Code</button>
            </form>
        <?php endif; ?>

        <div class="login-footer-links">
            Already registered? <a href="login.php" style="color: var(--olfu-green); font-weight: 700;">Sign in here</a>
            <br style="margin-bottom: 0.5rem;">
            <a href="../../index.php" style="margin-top: 0.4rem;">&larr; Return to Home Feed</a>
        </div>
    </main>

</body>
</html>