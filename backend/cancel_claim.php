<?php
date_default_timezone_set('Asia/Manila');
session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../index.php');
    exit;
}

$is_admin = !empty($_SESSION['admin_logged_in']);
$is_student = isset($_SESSION['user_id']) || isset($_SESSION['user_email']);
if (!$is_admin && !$is_student) {
    header('Location: ../index.php');
    exit;
}

$claim_id = isset($_POST['claim_id']) ? (int) $_POST['claim_id'] : 0;
if ($claim_id <= 0) {
    header('Location: ../index.php?claim_cancel=invalid');
    exit;
}

$db_candidates = [
    __DIR__ . '/db.php',
    __DIR__ . '/config/db.php',
    __DIR__ . '/login/database.php',
    __DIR__ . '/../config/db.php',
    __DIR__ . '/../db.php'
];
$conn = null;
foreach ($db_candidates as $db_path) {
    if (file_exists($db_path)) {
        require_once $db_path;
        if (isset($conn) && $conn instanceof mysqli) {
            break;
        }
    }
}

if (!($conn instanceof mysqli) || $conn->connect_error) {
    header('Location: ../index.php?claim_cancel=error');
    exit;
}

$cols_res = @$conn->query("SHOW COLUMNS FROM claims");
$cols = [];
if ($cols_res) {
    while ($c = $cols_res->fetch_assoc()) {
        $cols[] = strtolower((string) $c['Field']);
    }
}

$status_col = in_array('status', $cols, true) ? 'status' : (in_array('claim_status', $cols, true) ? 'claim_status' : '');
if ($status_col === '') {
    header('Location: ../index.php?claim_cancel=error');
    exit;
}

$current_user_id = $_SESSION['user_id'] ?? null;
$current_user_email = trim((string) ($_SESSION['user_email'] ?? ''));
$user_display = trim((string) ($_SESSION['user_name'] ?? ''));

$owner_parts = [];
$params = [];
$types = '';

if ($current_user_id !== null && in_array('user_id', $cols, true)) {
    $owner_parts[] = "user_id = ?";
    $params[] = (int) $current_user_id;
    $types .= 'i';
}
if ($current_user_email !== '') {
    foreach (['user_email', 'email', 'claimant_email', 'student_email'] as $ecol) {
        if (in_array($ecol, $cols, true)) {
            $owner_parts[] = "$ecol = ?";
            $params[] = $current_user_email;
            $types .= 's';
        }
    }
}
if ($user_display !== '') {
    foreach (['user_name', 'claimant_name', 'student_name'] as $ncol) {
        if (in_array($ncol, $cols, true)) {
            $owner_parts[] = "$ncol = ?";
            $params[] = $user_display;
            $types .= 's';
        }
    }
}

if (empty($owner_parts) && !$is_admin) {
    header('Location: ../index.php?claim_cancel=unauthorized');
    exit;
}

$sql = "UPDATE claims SET $status_col = 'CANCELLED' WHERE id = ? AND UPPER(TRIM($status_col)) = 'PENDING'";
$all_params = [$claim_id];
$all_types = 'i';

if (!$is_admin && !empty($owner_parts)) {
    $sql .= " AND (" . implode(' OR ', $owner_parts) . ")";
    foreach ($params as $p) {
        $all_params[] = $p;
    }
    $all_types .= $types;
}

$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param($all_types, ...$all_params);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    if ($affected > 0) {
        header('Location: ../index.php?claim_cancel=success');
        exit;
    }
}

header('Location: ../index.php?claim_cancel=failed');
exit;