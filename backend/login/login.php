<?php
// Start session so authenticated user data carries over across pages
session_start();

// Connect to MySQL database
require_once __DIR__ . '/database.php';

$error_message = '';

// Handle login form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Normalize email input and read submitted password
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    // Validate required fields and institutional email format
    if (empty($email) || empty($password)) {

        $error_message = 'Please provide your institutional account and password.';

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error_message = 'Invalid institutional credentials. Please try again.';

    } elseif (!preg_match('/^[a-zA-Z0-9._%+-]+@(student\.)?fatima\.edu\.ph$/', $email)) {

        $error_message = 'Invalid institutional credentials. Please try again.';

    } else {

        // Fetch matching user record by email
        $stmt = $conn->prepare("
            SELECT id, fullname, email, password, status
            FROM users
            WHERE email = ?
        ");

        $stmt->bind_param("s", $email);
        $stmt->execute();

        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();

        // Verify password hash against database record
        if ($user && password_verify($password, $user['password'])) {

            // Block accounts that are still pending approval or rejected
            if ($user['status'] === 'pending' ||
                $user['status'] === 'rejected') {

                $error_message = 'Your account is not approved yet.';

            } else {

                // Regenerate session ID to prevent session fixation
                session_regenerate_id(true);

                // Store authenticated session details
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_email'] = $user['email'];

                $_SESSION['user_name'] = !empty($user['fullname'])
                    ? $user['fullname']
                    : (strstr($user['email'], '@', true) ?: 'Student');

                // Default role to 'user' if not present on the fetched row
                $_SESSION['role'] = $user['role'] ?? 'user';

                // Mark account status as active upon successful sign-in
                $update = $conn->prepare(
                    "UPDATE users SET status = 'active' WHERE id = ?"
                );

                $update->bind_param("i", $user['id']);
                $update->execute();

                if ($update->affected_rows < 0) {
                    $error_message = 'Unable to update account status.';
                    $update->close();
                } else {
                    $update->close();

                    // Redirect based on role
                    if ($_SESSION['role'] === 'admin') {
                        header("Location: ../../admin_dashboard.php");
                    } else {
                        header("Location: ../../index.php");
                    }

                    exit();
                }
            }

        } else {
            $error_message = 'Invalid email or password. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Institutional Portal Sign In</title>
    <!-- Bumped version (?v=8) so browser loads the updated login.css instead of stale cache -->
    <link rel="stylesheet" href="../../frontend/css/login.css?v=8">
    <style>
        /* Match the deeper emerald campus background and fixed behavior */
        body {
            background-color: #002e17;
            background-image: linear-gradient(135deg, rgba(0, 77, 38, 0.85) 0%, rgba(0, 46, 23, 0.92) 100%),
                              url('../../frontend/assets/images/OLFU Front.png');
            background-position: center center;
            background-size: cover;
            background-repeat: no-repeat;
            background-attachment: fixed;
        }
    </style>
</head>
<body>

    <!-- Animated Ambient Glowing Orbs -->
    <div class="ambient-orb orb-1"></div>
    <div class="ambient-orb orb-2"></div>

    <main class="login-card">
        <!-- University Medallion with pulsing glow -->
        <div class="logo-badge">
            <img src="../../frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal">
        </div>
        <h1 class="login-title">Account Sign In</h1>
        <p class="login-sub">Our Lady of Fatima University • Antipolo Campus</p>

        <!-- Display validation or authentication error if present -->
        <?php if (!empty($error_message)): ?>
            <div class="error-banner">
                <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <form class="login-form" method="POST" action="">
            <div class="form-group">
                <label>FATIMA Account</label>
                <div class="input-wrapper">
                    <span class="input-icon">👤</span>
                    <input 
                        type="email" 
                        name="email" 
                        placeholder="FATIMA Email" 
                        autocomplete="username"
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
                        autocomplete="current-password"
                        required>
                </div>
            </div>

            <button type="submit" class="btn-signin">Sign In to Continue</button>
        </form>

        <div class="login-footer-links">
            Don't have an account yet? <a href="signup.php" style="color: var(--olfu-green); font-weight: 700;">Register here</a>
            <br style="margin-bottom: 0.5rem;">
            <a href="../../index.php" style="margin-top: 0.4rem;">&larr; Return to Home Feed</a>
        </div>
    </main>

</body>
</html>
