<?php
date_default_timezone_set('Asia/Manila');
session_start();

$redirect_base = '../index.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $redirect_base);
    exit();
}

$is_admin = !empty($_SESSION['admin_logged_in']);
$is_student = isset($_SESSION['user_id']) || isset($_SESSION['user_email']);
if (!$is_admin && !$is_student) {
    header('Location: ' . $redirect_base . '?report_remove=unauthorized');
    exit();
}

$raw_filename = trim((string) ($_POST['filename'] ?? ''));
$filename = basename($raw_filename);

if ($filename === '' || $filename === '.' || $filename === '..') {
    header('Location: ' . $redirect_base . '?report_remove=invalid_file');
    exit();
}

$root_dir = dirname(__DIR__);
$data_file = $root_dir . '/backend/admin/item_data.json';
$status_file = $root_dir . '/backend/admin/item_status.json';
$upload_path = $root_dir . '/uploads/' . $filename;

$items_data = file_exists($data_file)
    ? (json_decode(file_get_contents($data_file), true) ?: [])
    : [];

if (!is_array($items_data) || !isset($items_data[$filename]) || !is_array($items_data[$filename])) {
    header('Location: ' . $redirect_base . '?report_remove=not_found');
    exit();
}

$meta = $items_data[$filename];
$current_user_id = $_SESSION['user_id'] ?? null;
$current_user_email = trim((string) ($_SESSION['user_email'] ?? ''));
$user_display = $is_admin ? 'Custodian' : trim((string) ($_SESSION['user_name'] ?? ''));
$session_reported_files = $_SESSION['my_reported_files'] ?? [];
if (!is_array($session_reported_files)) {
    $session_reported_files = [];
}

$meta_email = trim((string) ($meta['email'] ?? $meta['reporter_email'] ?? $meta['submitted_by_email'] ?? ''));
$meta_name = trim((string) ($meta['reporter_name'] ?? $meta['submitted_by'] ?? ''));
$meta_uid = $meta['user_id'] ?? null;

$is_owner = (
    $is_admin
    || ($current_user_id !== null && $meta_uid !== null && (string) $meta_uid === (string) $current_user_id)
    || ($current_user_email !== '' && $meta_email !== '' && strcasecmp($meta_email, $current_user_email) === 0)
    || ($user_display !== '' && $meta_name !== '' && strcasecmp($meta_name, $user_display) === 0)
    || in_array($filename, $session_reported_files, true)
);

if (!$is_owner) {
    header('Location: ' . $redirect_base . '?report_remove=forbidden');
    exit();
}

// Mark report as removed/archived in item_data.json so it disappears from active reports & live feed
$items_data[$filename]['is_archived'] = true;
$items_data[$filename]['approval_status'] = 'archived';
$items_data[$filename]['removed_at'] = date('Y-m-d H:i:s');

$json_encoded = json_encode($items_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($json_encoded === false || @file_put_contents($data_file, $json_encoded . PHP_EOL, LOCK_EX) === false) {
    header('Location: ' . $redirect_base . '?report_remove=save_failed');
    exit();
}

// Clean up status entry if present
if (file_exists($status_file)) {
    $status_data = json_decode(file_get_contents($status_file), true);
    if (is_array($status_data) && isset($status_data[$filename])) {
        unset($status_data[$filename]);
        $status_encoded = json_encode($status_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($status_encoded !== false) {
            @file_put_contents($status_file, $status_encoded . PHP_EOL, LOCK_EX);
        }
    }
}

// Delete uploaded image file if it exists inside uploads/
$real_uploads = realpath($root_dir . '/uploads');
$real_target = realpath($upload_path);
if ($real_uploads !== false && $real_target !== false && strpos($real_target, $real_uploads . DIRECTORY_SEPARATOR) === 0 && is_file($real_target)) {
    @unlink($real_target);
}

// Clean up filename from session list if present
if (!empty($_SESSION['my_reported_files']) && is_array($_SESSION['my_reported_files'])) {
    $_SESSION['my_reported_files'] = array_values(array_filter(
        $_SESSION['my_reported_files'],
        fn($f) => (string) $f !== $filename
    ));
}

header('Location: ' . $redirect_base . '?report_remove=success');
exit();