<?php
// Start session so authenticated custodian access persists across admin pages
session_start();

$error_message = '';

// Process login form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Normalize submitted username and trim password input
    $staff_account = strtolower(trim($_POST['username'] ?? ''));
    $staff_pass    = trim($_POST['password'] ?? '');

    if (!empty($staff_account) && !empty($staff_pass)) {
        // Allowed custodian / security staff accounts
        $valid_accounts = [
            'custodian',
            'security',
            'custodian@fatima.edu.ph',
            'security@fatima.edu.ph',
            'desk@fatima.edu.ph'
        ];

        // Allowed passwords stored as SHA-1 hashes
        $valid_password_hashes = [
            sha1('fatima123'),
            sha1('admin123')
        ];

        // Hash the user's input using SHA-1 before comparing
        $input_hash = sha1($staff_pass);

        // Strict comparison against whitelisted accounts and SHA-1 password hashes
        if (in_array($staff_account, $valid_accounts, true) && in_array($input_hash, $valid_password_hashes, true)) {
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_user'] = 'Campus Custodian Desk';
            header("Location: dashboard.php");
            exit();
        } else {
            $error_message = 'Invalid staff credentials. Access denied.';
        }
    } else {
        $error_message = 'Please provide both staff account and password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- iPhone viewport-fit support -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Campus Custodian Portal - OLFU</title>
    <!-- Shared login layout and form styling -->
    <link rel="stylesheet" href="../../frontend/css/login.css?v=8">
    <style>
        /* Use dynamic viewport height and allow scroll on short mobile screens so keyboard won't cut off fields */
        html, body {
            min-height: 100vh;
            min-height: 100dvh;
            overflow-x: hidden;
        }

        /* Exact same emerald gradient and campus background */
        body {
            background-color: #002e17;
            background-image: linear-gradient(135deg, rgba(0, 77, 38, 0.85) 0%, rgba(0, 46, 23, 0.92) 100%),
                              url('../../frontend/assets/images/OLFU Front.png');
            background-position: center center;
            background-size: cover;
            background-repeat: no-repeat;
            background-attachment: fixed;
            padding: calc(1rem + env(safe-area-inset-top)) 1rem calc(1rem + env(safe-area-inset-bottom));
        }

        .login-card {
            padding: 1.85rem 1.5rem;
            max-width: 410px;
            width: 100%;
        }

        /* 16px input font-size prevents iOS Safari auto-zoom on focus */
        .login-card input {
            font-size: 16px;
        }

        .login-sub {
            margin-bottom: 1.2rem;
        }

        /* Badge highlighting the restricted security/custodian desk */
        .staff-badge-label {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            font-size: 0.7rem;
            font-weight: 800;
            padding: 3px 10px;
            border-radius: 20px;
            letter-spacing: 0.8px;
            margin-bottom: 0.45rem;
            border: 1px solid #fde68a;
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

    <!-- Ambient Glowing Orbs -->
    <div class="ambient-orb orb-1"></div>
    <div class="ambient-orb orb-2"></div>

    <main class="login-card">
        <!-- University Medallion -->
        <div class="logo-badge">
            <img src="../../frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal">
        </div>

        <span class="staff-badge-label">CAMPUS SECURITY & RECOVERY DESK</span>
        <h1 class="login-title">Custodian Access</h1>
        <p class="login-sub">Facility Log & Belongings Management</p>

        <?php if (!empty($error_message)): ?>
            <div class="error-banner">
                <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <form class="login-form" method="POST" action="">
            <div class="form-group">
                <label>Staff Account</label>
                <div class="input-wrapper">
                    <span class="input-icon">🛡️</span>
                    <input 
                        type="text" 
                        name="username" 
                        placeholder="custodian@fatima.edu.ph" 
                        autocomplete="username"
                        required>
                </div>
            </div>

            <div class="form-group">
                <label>Security Key</label>
                <div class="input-wrapper">
                    <span class="input-icon">🔑</span>
                    <input 
                        type="password" 
                        name="password" 
                        placeholder="••••••••" 
                        autocomplete="current-password"
                        required>
                </div>
            </div>

            <button type="submit" class="btn-signin">Verify & Access Dashboard</button>
        </form>

        <div class="login-footer-links">
            <a href="../../index.php">&larr; Return to Public Feed</a>
        </div>
    </main>

</body>
</html>