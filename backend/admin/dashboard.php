<?php
// Start admin session and configure timezone
date_default_timezone_set('Asia/Manila');
session_start();

// Enforce custodian access
if (empty($_SESSION['admin_logged_in'])) {
    header("Location: login.php");
    exit();
}

// Handle secure logout
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    unset($_SESSION['admin_logged_in']);
    unset($_SESSION['admin_user']);
    session_destroy();
    header("Location: ../../index.php");
    exit();
}

// Connect to database and load mailer helpers
require_once __DIR__ . '/../login/database.php';
require_once __DIR__ . '/../mailer.php';

$upload_dir = realpath(__DIR__ . '/../../uploads');
$data_file  = __DIR__ . '/item_data.json';

// Load persistent item metadata (status, location, approval, and archive state)
$items_data = file_exists($data_file) ? (json_decode(file_get_contents($data_file), true) ?: []) : [];

// Resolve reporter name from metadata, users table, or active session before Campus Desk
function resolve_reporter_display_name(array $meta, $conn = null): string {
    foreach (['reporter_name', 'submitted_by', 'reporter', 'user_name', 'student_name', 'full_name', 'name'] as $field) {
        $val = trim((string) ($meta[$field] ?? ''));
        if ($val !== '') {
            return $val;
        }
    }

    $email = trim((string) ($meta['reporter_email'] ?? $meta['email'] ?? $meta['submitted_by_email'] ?? $meta['student_email'] ?? ''));
    $uid = $meta['user_id'] ?? null;

    if ($conn instanceof mysqli && !$conn->connect_error) {
        $users_check = @$conn->query("SHOW TABLES LIKE 'users'");
        if ($users_check && $users_check->num_rows > 0) {
            $cols_res = @$conn->query("SHOW COLUMNS FROM users");
            if ($cols_res) {
                $cols = [];
                while ($c = $cols_res->fetch_assoc()) {
                    $cols[] = strtolower((string) $c['Field']);
                }

                $name_cols = array_values(array_intersect(['full_name', 'name', 'user_name', 'username', 'student_name'], $cols));
                if (!empty($name_cols)) {
                    $select_expr = count($name_cols) > 1
                        ? ("COALESCE(" . implode(', ', array_map(fn($col) => "NULLIF($col, '')", $name_cols)) . ") AS resolved_name")
                        : ($name_cols[0] . " AS resolved_name");

                    if ($email !== '' && in_array('email', $cols, true)) {
                        $stmt = @$conn->prepare("SELECT $select_expr FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) LIMIT 1");
                        if ($stmt) {
                            $stmt->bind_param("s", $email);
                            if ($stmt->execute()) {
                                $res = $stmt->get_result();
                                if ($res && ($row = $res->fetch_assoc())) {
                                    $found_name = trim((string) ($row['resolved_name'] ?? ''));
                                    if ($found_name !== '') {
                                        $stmt->close();
                                        return $found_name;
                                    }
                                }
                            }
                            $stmt->close();
                        }
                    }

                    if ($uid !== null && $uid !== '' && is_numeric($uid) && in_array('id', $cols, true)) {
                        $uid_int = (int) $uid;
                        $stmt = @$conn->prepare("SELECT $select_expr FROM users WHERE id = ? LIMIT 1");
                        if ($stmt) {
                            $stmt->bind_param("i", $uid_int);
                            if ($stmt->execute()) {
                                $res = $stmt->get_result();
                                if ($res && ($row = $res->fetch_assoc())) {
                                    $found_name = trim((string) ($row['resolved_name'] ?? ''));
                                    if ($found_name !== '') {
                                        $stmt->close();
                                        return $found_name;
                                    }
                                }
                            }
                            $stmt->close();
                        }
                    }
                }
            }
        }
    }

    foreach (['user_name', 'student_name', 'full_name', 'name'] as $sess_key) {
        $sess_val = trim((string) ($_SESSION[$sess_key] ?? ''));
        if ($sess_val !== '') {
            return $sess_val;
        }
    }

    return 'Campus Desk';
}

// Format reported timestamp from metadata or file modification time
function format_reported_datetime(array $meta, string $img_path): string {
    $raw_submitted = trim((string) ($meta['submitted_at'] ?? ''));
    if ($raw_submitted !== '') {
        $ts = strtotime($raw_submitted);
        if ($ts !== false) {
            return date('M d, Y - h:i A', $ts);
        }
    }
    if (file_exists($img_path)) {
        $mtime = @filemtime($img_path);
        if ($mtime !== false) {
            return date('M d, Y - h:i A', $mtime);
        }
    }
    return 'Date not recorded';
}

// Check whether an item record is archived
function is_item_archived(array $meta): bool {
    $approval_state = strtolower(trim((string) ($meta['approval_status'] ?? 'approved')));
    return ($approval_state === 'archived') || !empty($meta['is_archived']);
}

// Resolve effective workflow state for an item record
function get_effective_approval_state(array $meta): string {
    if (is_item_archived($meta)) {
        return 'archived';
    }
    return strtolower(trim((string) ($meta['approval_status'] ?? 'approved')));
}

// Calculate live inventory counters excluding archived or non-approved items
function calculate_live_metrics(array $items_data, $upload_dir): array {
    $approved_files = [];
    if ($upload_dir && is_dir($upload_dir)) {
        foreach (glob($upload_dir . DIRECTORY_SEPARATOR . '*.{jpg,jpeg,png,webp,gif}', GLOB_BRACE) ?: [] as $p) {
            $fn = basename($p);
            $meta = is_array($items_data[$fn] ?? null) ? $items_data[$fn] : [];
            if (get_effective_approval_state($meta) === 'approved') {
                $approved_files[] = $fn;
            }
        }
    }
    $total = count($approved_files);
    $claimed = 0;
    foreach ($approved_files as $fn) {
        if (($items_data[$fn]['status'] ?? '') === 'CLAIMED') {
            $claimed++;
        }
    }
    return [
        'total'      => $total,
        'claimed'    => $claimed,
        'in_custody' => $total - $claimed
    ];
}

// Handle pending report approval or rejection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approval_action'])) {
    $target_file = basename((string) ($_POST['filename'] ?? ''));
    $decision    = strtolower(trim((string) ($_POST['approval_action'] ?? '')));

    if ($target_file !== '' && isset($items_data[$target_file]) && is_array($items_data[$target_file])) {
        if ($decision === 'approve') {
            $items_data[$target_file]['approval_status'] = 'approved';
            $items_data[$target_file]['is_archived'] = false;
            unset($items_data[$target_file]['archived_at']);
            $items_data[$target_file]['status'] = 'IN CUSTODY';
            $items_data[$target_file]['approved_at'] = date('c');
            if (empty($items_data[$target_file]['submitted_at'])) {
                $items_data[$target_file]['submitted_at'] = date('c');
            }
            unset($items_data[$target_file]['approval_token']);
            file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));

            $recipient_email = trim((string) ($items_data[$target_file]['reporter_email'] ?? $items_data[$target_file]['email'] ?? ''));
            if ($recipient_email !== '' && filter_var($recipient_email, FILTER_VALIDATE_EMAIL)) {
                $clean_fallback = ucwords(str_replace('_', ' ', preg_replace('/^\d+_/', '', pathinfo($target_file, PATHINFO_FILENAME))));
                $reporter_name  = resolve_reporter_display_name($items_data[$target_file], $conn ?? null);
                $item_title     = trim((string) ($items_data[$target_file]['item_name'] ?? $clean_fallback));
                $report_kind    = strtoupper(trim((string) ($items_data[$target_file]['report_type'] ?? 'LOST')));
                $item_loc       = trim((string) ($items_data[$target_file]['location'] ?? 'OLFU Antipolo Campus'));

                sendReportApprovedEmail($recipient_email, $reporter_name, $item_title, $report_kind, $item_loc);
            }
        } elseif ($decision === 'reject') {
            $items_data[$target_file]['approval_status'] = 'rejected';
            $items_data[$target_file]['is_archived'] = false;
            $items_data[$target_file]['status'] = 'REJECTED';
            $items_data[$target_file]['reviewed_at'] = date('c');
            unset($items_data[$target_file]['approval_token']);
            file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));

            $recipient_email = trim((string) ($items_data[$target_file]['reporter_email'] ?? $items_data[$target_file]['email'] ?? ''));
            if ($recipient_email !== '' && filter_var($recipient_email, FILTER_VALIDATE_EMAIL)) {
                $clean_fallback = ucwords(str_replace('_', ' ', preg_replace('/^\d+_/', '', pathinfo($target_file, PATHINFO_FILENAME))));
                $reporter_name  = resolve_reporter_display_name($items_data[$target_file], $conn ?? null);
                $item_title     = trim((string) ($items_data[$target_file]['item_name'] ?? $clean_fallback));
                $report_kind    = strtoupper(trim((string) ($items_data[$target_file]['report_type'] ?? 'LOST')));
                $item_loc       = trim((string) ($items_data[$target_file]['location'] ?? 'OLFU Antipolo Campus'));

                sendReportRejectedEmail($recipient_email, $reporter_name, $item_title, $report_kind, $item_loc);
            }
        }
    }

    header("Location: dashboard.php?view=approvals");
    exit();
}

// Handle AJAX custody status toggle for inventory items
if (isset($_POST['ajax_toggle'])) {
    $target_file = basename($_POST['filename'] ?? '');
    $current_status = $items_data[$target_file]['status'] ?? 'IN CUSTODY';
    $new_status = ($current_status === 'CLAIMED') ? 'IN CUSTODY' : 'CLAIMED';

    if (!isset($items_data[$target_file]) || !is_array($items_data[$target_file])) {
        $items_data[$target_file] = [];
    }
    $items_data[$target_file]['status'] = $new_status;
    if (!is_item_archived($items_data[$target_file])) {
        $items_data[$target_file]['approval_status'] = 'approved';
    }
    file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));

    $metrics = calculate_live_metrics($items_data, $upload_dir);

    header('Content-Type: application/json');
    echo json_encode([
        'success'    => true,
        'new_status' => $new_status,
        'in_custody' => $metrics['in_custody'],
        'claimed'    => $metrics['claimed'],
        'badge_id'   => md5($target_file)
    ]);
    exit();
}

// Handle AJAX claim status toggle and sync matching inventory status
if (isset($_POST['ajax_claim_status'])) {
    $claim_id = intval($_POST['claim_id'] ?? 0);
    $status_stmt = $conn->prepare("SELECT item_name, claim_status FROM claims WHERE id = ?");
    $status_stmt->bind_param("i", $claim_id);
    $status_stmt->execute();
    $curr = $status_stmt->get_result()->fetch_assoc();
    $status_stmt->close();

    if ($curr) {
        $updated_status = ($curr['claim_status'] === 'APPROVED') ? 'PENDING' : 'APPROVED';
        $update_stmt = $conn->prepare("UPDATE claims SET claim_status = ? WHERE id = ?");
        $update_stmt->bind_param("si", $updated_status, $claim_id);
        $update_stmt->execute();
        $update_stmt->close();

        // Sync matching item status in item_data.json
        $target_item_name = strtolower(trim($curr['item_name']));
        $inventory_status = ($updated_status === 'APPROVED') ? 'CLAIMED' : 'IN CUSTODY';

        foreach ($items_data as $filename => &$item_meta) {
            if (!is_array($item_meta)) {
                continue;
            }
            $clean_name = preg_replace('/^\d+_/', '', pathinfo($filename, PATHINFO_FILENAME));
            $clean_name = strtolower(str_replace('_', ' ', $clean_name));
            if ($clean_name === $target_item_name) {
                $item_meta['status'] = $inventory_status;
            }
        }
        unset($item_meta);
        file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));

        $metrics = calculate_live_metrics($items_data, $upload_dir);

        header('Content-Type: application/json');
        echo json_encode([
            'success'    => true,
            'new_status' => $updated_status,
            'in_custody' => $metrics['in_custody'],
            'claimed'    => $metrics['claimed']
        ]);
        exit();
    }
    header('Content-Type: application/json');
    echo json_encode(['success' => false]);
    exit();
}

// Handle claim record removal
if (isset($_GET['delete_claim'])) {
    $del_id = intval($_GET['delete_claim']);
    $del_stmt = $conn->prepare("DELETE FROM claims WHERE id = ?");
    $del_stmt->bind_param("i", $del_id);
    $del_stmt->execute();
    $del_stmt->close();
    header("Location: dashboard.php?view=claims");
    exit();
}

// Archive an item instead of hard-deleting it so it stays in admin archive and leaves the student feed
if (isset($_GET['archive'])) {
    $target_file = basename($_GET['archive']);
    $full_path = $upload_dir ? ($upload_dir . DIRECTORY_SEPARATOR . $target_file) : '';

    if ($target_file !== '' && (($full_path !== '' && file_exists($full_path)) || isset($items_data[$target_file]))) {
        if (!isset($items_data[$target_file]) || !is_array($items_data[$target_file])) {
            $clean_fallback = ucwords(str_replace('_', ' ', preg_replace('/^\d+_/', '', pathinfo($target_file, PATHINFO_FILENAME))));
            $items_data[$target_file] = [
                'item_name'   => $clean_fallback,
                'status'      => 'IN CUSTODY',
                'report_type' => 'LOST'
            ];
        }
        if (empty($items_data[$target_file]['previous_approval_status'])) {
            $prev_state = strtolower(trim((string) ($items_data[$target_file]['approval_status'] ?? 'approved')));
            $items_data[$target_file]['previous_approval_status'] = ($prev_state !== '' && $prev_state !== 'archived') ? $prev_state : 'approved';
        }
        $items_data[$target_file]['approval_status'] = 'archived';
        $items_data[$target_file]['is_archived'] = true;
        $items_data[$target_file]['archived_at'] = date('c');
        file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));
    }
    header("Location: dashboard.php");
    exit();
}

// Restore an archived item back to active inventory and feed
if (isset($_GET['restore'])) {
    $target_file = basename($_GET['restore']);
    if ($target_file !== '' && isset($items_data[$target_file]) && is_array($items_data[$target_file])) {
        $restore_state = strtolower(trim((string) ($items_data[$target_file]['previous_approval_status'] ?? 'approved')));
        if (!in_array($restore_state, ['approved', 'pending'], true)) {
            $restore_state = 'approved';
        }
        $items_data[$target_file]['approval_status'] = $restore_state;
        $items_data[$target_file]['is_archived'] = false;
        unset($items_data[$target_file]['archived_at'], $items_data[$target_file]['previous_approval_status']);
        if ($restore_state === 'approved' && empty($items_data[$target_file]['status'])) {
            $items_data[$target_file]['status'] = 'IN CUSTODY';
        }
        file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));
    }
    header("Location: dashboard.php?view=archive");
    exit();
}

// Handle direct custodian item registration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_report'])) {
    $item_title   = trim($_POST['item_name'] ?? '');
    $raw_facility = trim($_POST['building'] ?? '');

    if ($raw_facility === 'Others') {
        $exact_location = trim($_POST['custom_building'] ?? 'Other Campus Spot');
        if (empty($exact_location)) {
            $exact_location = 'Campus Grounds';
        }
    } else {
        $exact_location = $raw_facility;
    }

    if (!empty($item_title) && isset($_FILES['item_image']) && $_FILES['item_image']['error'] === UPLOAD_ERR_OK) {
        $file_tmp  = $_FILES['item_image']['tmp_name'];
        $file_ext  = strtolower(pathinfo($_FILES['item_image']['name'], PATHINFO_EXTENSION));
        $allowed   = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

        if (in_array($file_ext, $allowed)) {
            $clean_title  = preg_replace('/[^a-zA-Z0-9_-]/', '', str_replace(' ', '_', $item_title));
            $new_filename = time() . '_' . $clean_title . '.' . $file_ext;

            if (move_uploaded_file($file_tmp, $upload_dir . DIRECTORY_SEPARATOR . $new_filename)) {
                $custodian_reporter = trim((string) ($_SESSION['admin_user'] ?? 'Custodian'));
                $items_data[$new_filename] = [
                    'item_name'       => $item_title,
                    'status'          => 'IN CUSTODY',
                    'approval_status' => 'approved',
                    'is_archived'     => false,
                    'report_type'     => 'FOUND',
                    'location'        => $exact_location,
                    'reporter_name'   => $custodian_reporter !== '' ? $custodian_reporter : 'Custodian',
                    'submitted_at'    => date('c')
                ];
                file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));
                header("Location: dashboard.php");
                exit();
            }
        }
    }
}

// Scan uploaded files and group into active feed, pending approvals, and archive
$images = [];
$pending_approvals = [];
$archived_items = [];
$inventory_by_name = [];
$default_spots = [
    'Vicente M. Santos Bldg (VMS)',
    'Juliet Santos Bldg (JSB)',
    'St. John the Baptist Hall (SJBH)',
    'St. Catherine Hall (SCH)'
];

if ($upload_dir && is_dir($upload_dir)) {
    $scanned = glob($upload_dir . DIRECTORY_SEPARATOR . '*.{jpg,jpeg,png,webp,gif}', GLOB_BRACE);
    if ($scanned) {
        rsort($scanned);
        foreach ($scanned as $img_path) {
            $fn = basename($img_path);
            $meta = is_array($items_data[$fn] ?? null) ? $items_data[$fn] : [];
            $approval_state = get_effective_approval_state($meta);
            $clean_title = preg_replace('/^\d+_/', '', pathinfo($fn, PATHINFO_FILENAME));
            $resolved_name = (string) ($meta['item_name'] ?? ucwords(str_replace('_', ' ', $clean_title)));
            $reported_dt = format_reported_datetime($meta, $img_path);
            $loc_val = (string) ($meta['location'] ?? $default_spots[crc32($fn) % count($default_spots)]);
            $rep_type = strtoupper((string) ($meta['report_type'] ?? 'LOST'));
            $rep_name = resolve_reporter_display_name($meta, $conn ?? null);
            $cust_status = strtoupper((string) ($meta['status'] ?? 'IN CUSTODY'));
            $web_img_path = '../../uploads/' . $fn;

            if ($approval_state !== 'archived') {
                $name_key = strtolower(trim($resolved_name));
                if ($name_key !== '' && !isset($inventory_by_name[$name_key])) {
                    $inventory_by_name[$name_key] = [
                        'filename'      => $fn,
                        'img_url'       => $web_img_path,
                        'item_name'     => $resolved_name,
                        'report_type'   => $rep_type,
                        'location'      => $loc_val,
                        'reporter_name' => $rep_name,
                        'reported_dt'   => $reported_dt,
                        'status'        => $cust_status
                    ];
                }
            }

            if ($approval_state === 'archived') {
                $archived_dt = 'Archived on record';
                if (!empty($meta['archived_at']) && strtotime((string) $meta['archived_at']) !== false) {
                    $archived_dt = date('M d, Y - h:i A', strtotime((string) $meta['archived_at']));
                }
                $archived_items[] = [
                    'filename'      => $fn,
                    'item_name'     => $resolved_name,
                    'report_type'   => $rep_type,
                    'location'      => $loc_val,
                    'reporter_name' => $rep_name,
                    'reported_dt'   => $reported_dt,
                    'archived_dt'   => $archived_dt,
                    'status'        => $cust_status
                ];
            } elseif ($approval_state === 'pending') {
                $pending_approvals[] = [
                    'filename'      => $fn,
                    'item_name'     => $resolved_name,
                    'report_type'   => $rep_type,
                    'location'      => $loc_val,
                    'reporter_name' => $rep_name,
                    'reporter_email'=> (string) ($meta['reporter_email'] ?? ''),
                    'reported_dt'   => $reported_dt
                ];
            } elseif ($approval_state === 'approved') {
                $images[] = [
                    'path'          => $img_path,
                    'filename'      => $fn,
                    'item_name'     => $resolved_name,
                    'report_type'   => $rep_type,
                    'reporter_name' => $rep_name,
                    'reported_dt'   => $reported_dt
                ];
            }
        }
    }
}

$total_pending_approvals = count($pending_approvals);
$total_archived = count($archived_items);
$total_items = count($images);
$claimed_count = 0;
foreach ($images as $img_item) {
    $fn = $img_item['filename'];
    if (($items_data[$fn]['status'] ?? 'IN CUSTODY') === 'CLAIMED') {
        $claimed_count++;
    }
}
$in_custody_count = $total_items - $claimed_count;

// Fetch all student claim requests from MySQL
$claims_list = [];
$claims_result = $conn->query("SELECT * FROM claims ORDER BY submitted_at DESC");
if ($claims_result) {
    while ($row = $claims_result->fetch_assoc()) {
        $claims_list[] = $row;
    }
}
$total_claims = count($claims_list);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- Mobile viewport with safe-area support -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Custodian Console - OLFU Antipolo</title>
    <style>
        /* Theme variables and base reset */
        :root {
            --olfu-green: #005a36;
            --olfu-hover: #004428;
            --olfu-dark: #003620;
            --olfu-gold: #f4c430;
            --olfu-light: #e8f5e9;
            --bg: #f4f6f8;
            --card-bg: #ffffff;
            --text-primary: #1e293b;
            --text-secondary: #64748b;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            -webkit-tap-highlight-color: transparent;
        }

        html, body {
            overflow-x: hidden;
            width: 100%;
        }

        body {
            background-color: var(--bg);
            color: var(--text-primary);
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
        }

        /* Fixed top navigation bar with iPhone safe-area-inset-top */
        .navbar {
            background: linear-gradient(135deg, rgba(0, 90, 54, 0.98) 0%, rgba(0, 68, 40, 0.99) 100%);
            padding: calc(0.85rem + env(safe-area-inset-top)) 0 0.85rem;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 1000;
            width: 100%;
        }

        .nav-container {
            max-width: 1200px;
            margin: auto;
            padding: 0 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.5rem;
        }

        .brand-link {
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
            min-width: 0;
        }

        .logo-circle {
            width: 44px;
            height: 44px;
            background: #ffffff;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 10px rgba(0,0,0,0.25);
            border: 2px solid var(--olfu-gold);
            overflow: hidden;
            flex-shrink: 0;
        }

        .brand-logo {
            width: 34px;
            height: 34px;
            object-fit: contain;
        }

        .brand-text {
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 2px;
            min-width: 0;
        }

        .brand-header-row {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .brand-title {
            font-size: 1.35rem;
            font-weight: 900;
            letter-spacing: 1px;
            color: #ffffff;
            line-height: 1;
            white-space: nowrap;
        }

        .brand-campus {
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 1px;
            color: var(--olfu-gold);
            text-transform: uppercase;
            border-left: 2px solid rgba(255,255,255,0.3);
            padding-left: 8px;
            white-space: nowrap;
        }

        .brand-portal {
            font-size: 0.78rem;
            font-weight: 500;
            color: var(--olfu-light);
            opacity: 0.95;
            letter-spacing: 0.3px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .nav-right-actions {
            display: flex;
            align-items: center;
            gap: 0.6rem;
            flex-shrink: 0;
        }

        /* Sidebar drawer and navigation controls */
        .burger-btn {
            background: rgba(255, 255, 255, 0.15);
            border: 1.5px solid rgba(255, 255, 255, 0.35);
            border-radius: 8px;
            cursor: pointer;
            padding: 7px 9px;
            display: flex;
            flex-direction: column;
            gap: 4px;
            transition: all 0.2s ease;
            flex-shrink: 0;
        }

        .burger-btn:hover {
            background: rgba(255, 255, 255, 0.25);
            transform: scale(1.05);
        }

        .burger-bar {
            width: 18px;
            height: 2px;
            background-color: #ffffff;
            border-radius: 2px;
        }

        .sidebar-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            backdrop-filter: blur(4px);
            z-index: 2000;
            display: none;
            cursor: pointer;
        }

        .sidebar-overlay.active {
            display: block;
        }

        .sidebar-drawer {
            position: fixed;
            top: 0;
            right: -320px;
            width: 290px;
            max-width: 85vw;
            height: 100vh;
            height: 100dvh;
            background: rgba(255, 255, 255, 0.98);
            backdrop-filter: blur(16px);
            box-shadow: -6px 0 25px rgba(0, 0, 0, 0.15);
            z-index: 2001;
            display: flex;
            flex-direction: column;
            transition: right 0.35s ease;
            padding: calc(1.35rem + env(safe-area-inset-top)) 1.25rem calc(1.35rem + env(safe-area-inset-bottom));
        }

        .sidebar-drawer.active {
            right: 0;
        }

        .sidebar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 0.9rem;
            border-bottom: 1px solid #e2e8f0;
            margin-bottom: 1.1rem;
        }

        .sidebar-header h3 {
            color: var(--olfu-green);
            font-size: 1.15rem;
            font-weight: 800;
        }

        .sidebar-close {
            font-size: 1.8rem;
            cursor: pointer;
            color: var(--text-secondary);
            line-height: 1;
            padding: 2px 6px;
        }

        .sidebar-section-title {
            font-size: 0.72rem;
            text-transform: uppercase;
            color: #94a3b8;
            font-weight: 800;
            letter-spacing: 0.8px;
            padding: 0 0.5rem;
            margin-top: 0.6rem;
            margin-bottom: 0.35rem;
        }

        .sidebar-links {
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
        }

        .sidebar-links a, .sidebar-links button {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.78rem 0.95rem;
            text-decoration: none;
            color: var(--text-primary);
            font-weight: 600;
            font-size: 0.9rem;
            border-radius: 8px;
            transition: all 0.2s ease;
            background: transparent;
            border: none;
            cursor: pointer;
            width: 100%;
            text-align: left;
        }

        .sidebar-links a:hover, .sidebar-links button:hover {
            background: var(--olfu-light);
            color: var(--olfu-green);
            transform: translateX(4px);
        }

        .sidebar-claims-btn {
            background: rgba(244, 196, 48, 0.15) !important;
            border: 1px solid var(--olfu-gold) !important;
            color: #004428 !important;
            font-weight: 700 !important;
        }

        .sidebar-logout-link {
            background: #fef2f2 !important;
            border: 1px solid #fecaca !important;
            color: #b91c1c !important;
            font-weight: 700 !important;
        }

        .sidebar-logout-link:hover {
            background: #ef4444 !important;
            color: #ffffff !important;
        }

        .counter-badge {
            background: #dc2626;
            color: #ffffff;
            font-size: 0.7rem;
            padding: 2px 7px;
            border-radius: 12px;
            font-weight: 800;
        }

        .counter-badge-neutral {
            background: #475569;
            color: #ffffff;
            font-size: 0.7rem;
            padding: 2px 7px;
            border-radius: 12px;
            font-weight: 800;
        }

        /* Main dashboard layout and header card */
        .dash-container {
            max-width: 1200px;
            margin: calc(5.5rem + env(safe-area-inset-top)) auto 1.5rem;
            padding: 0 1rem;
            width: 100%;
            flex-grow: 1;
        }

        .welcome-box {
            background: #ffffff;
            padding: 1.25rem 1.5rem;
            border-radius: 14px;
            border-left: 5px solid var(--olfu-gold);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.05);
            margin-bottom: 1.5rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .welcome-text h1 {
            font-size: 1.25rem;
            color: var(--olfu-green);
            font-weight: 800;
        }

        .welcome-text p {
            color: var(--text-secondary);
            font-size: 0.85rem;
            margin-top: 4px;
            line-height: 1.45;
        }

        .btn-open-modal {
            background: var(--olfu-green);
            color: #ffffff;
            padding: 0.72rem 1.2rem;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            font-weight: 800;
            font-size: 0.85rem;
            box-shadow: 0 2px 6px rgba(0,0,0,0.1);
            transition: all 0.2s ease;
            white-space: nowrap;
        }

        .btn-open-modal:hover {
            background: var(--olfu-hover);
        }

        /* Metric cards with bottom-aligned values for even horizontal alignment */
        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }

        .metric-card {
            background: #ffffff;
            padding: 1.2rem;
            border-radius: 14px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
            border-top: 4px solid var(--olfu-green);
            display: flex;
            flex-direction: column;
            min-height: 112px;
        }

        .metric-card.clickable-metric {
            cursor: pointer;
            transition: transform 0.16s ease, box-shadow 0.16s ease;
        }

        .metric-card.clickable-metric:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 18px rgba(0, 0, 0, 0.08);
        }

        .metric-label {
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            color: var(--text-secondary);
            letter-spacing: 0.5px;
            line-height: 1.3;
        }

        .metric-value {
            font-size: 1.8rem;
            font-weight: 900;
            color: var(--olfu-green);
            margin-top: auto;
            padding-top: 0.5rem;
            line-height: 1.1;
            font-variant-numeric: tabular-nums;
        }

        /* Data tables with smooth horizontal scrolling on narrow mobile screens */
        .table-card {
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            margin-bottom: 2rem;
        }

        .table-header {
            padding: 1rem 1.25rem;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.5rem;
            flex-wrap: wrap;
        }

        .table-header h2 {
            font-size: 1.05rem;
            font-weight: 800;
            color: var(--text-primary);
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 0.85rem;
            min-width: 620px;
        }

        .data-table th {
            background: #f8fafc;
            padding: 0.8rem 1rem;
            font-weight: 700;
            color: var(--text-secondary);
            border-bottom: 1px solid #e2e8f0;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .data-table td {
            padding: 0.85rem 1rem;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
            color: var(--text-primary);
        }

        .data-table tr:hover {
            background: #f8fafc;
        }

        .item-cell-group {
            display: inline-flex;
            align-items: center;
            gap: 0.65rem;
        }

        .item-click-link {
            font-weight: 700;
            color: var(--text-primary);
            cursor: pointer;
            display: inline-block;
        }

        .item-click-link:hover {
            color: var(--olfu-green);
            text-decoration: underline;
        }

        .item-thumb {
            width: 44px;
            height: 44px;
            border-radius: 8px;
            object-fit: cover;
            border: 1px solid #e2e8f0;
            background: #f1f5f9;
            cursor: pointer;
            flex-shrink: 0;
        }

        .item-thumb-placeholder {
            width: 44px;
            height: 44px;
            border-radius: 8px;
            border: 1px dashed #cbd5e1;
            background: #f8fafc;
            color: var(--text-secondary);
            font-size: 1rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .status-badge {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 0.5px;
            border: none;
            cursor: pointer;
            outline: none;
            transition: transform 0.15s ease;
            white-space: nowrap;
        }

        .badge-custody {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
        }

        .badge-claimed {
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #bbf7d0;
        }

        .badge-pending {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }

        .badge-archived {
            background: #e2e8f0;
            color: #334155;
            border: 1px solid #cbd5e1;
        }

        .action-group {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            flex-wrap: nowrap;
        }

        .btn-approve {
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #86efac;
            padding: 0.42rem 0.75rem;
            border-radius: 6px;
            font-size: 0.78rem;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            white-space: nowrap;
            transition: all 0.2s ease;
        }

        .btn-approve:hover {
            background: #16a34a;
            color: #ffffff;
        }

        .btn-archive {
            background: #f1f5f9;
            color: #334155;
            border: 1px solid #cbd5e1;
            padding: 0.42rem 0.78rem;
            border-radius: 6px;
            font-size: 0.78rem;
            font-weight: 700;
            text-decoration: none;
            display: inline-block;
            transition: all 0.2s ease;
            white-space: nowrap;
            cursor: pointer;
        }

        .btn-archive:hover {
            background: #334155;
            color: #ffffff;
            border-color: #334155;
        }

        .btn-delete {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fca5a5;
            padding: 0.42rem 0.78rem;
            border-radius: 6px;
            font-size: 0.78rem;
            font-weight: 700;
            text-decoration: none;
            display: inline-block;
            transition: all 0.2s ease;
            white-space: nowrap;
            cursor: pointer;
        }

        .btn-delete:hover {
            background: #ef4444;
            color: #ffffff;
        }

        /* Feed preview grid */
        .preview-section {
            background: #ffffff;
            border-radius: 14px;
            padding: 1.25rem;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
            display: none;
        }

        .preview-header {
            margin-bottom: 1.25rem;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 0.8rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.75rem;
            flex-wrap: wrap;
        }

        .preview-header h2 {
            font-size: 1.15rem;
            font-weight: 800;
            color: var(--olfu-green);
        }

        .preview-header p {
            font-size: 0.82rem;
            color: var(--text-secondary);
            margin-top: 2px;
        }

        .items-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1.25rem;
        }

        @media (max-width: 900px) {
            .items-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 600px) {
            .items-grid {
                grid-template-columns: 1fr;
            }
        }

        .preview-card {
            background: #ffffff;
            border-radius: 14px;
            overflow: hidden;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 14px rgba(0,0,0,0.04);
            display: flex;
            flex-direction: column;
            position: relative;
            cursor: pointer;
            transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease;
        }

        .preview-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 22px rgba(0, 90, 54, 0.09);
            border-color: var(--olfu-green);
        }

        .preview-badge {
            position: absolute;
            top: 10px;
            left: 10px;
            padding: 4px 9px;
            border-radius: 20px;
            font-size: 0.68rem;
            font-weight: 800;
            z-index: 2;
        }

        .badge-lost-tag {
            background: #fee2e2;
            color: #d9383a;
        }

        .badge-claimed-tag {
            background: #dcfce7;
            color: #15803d;
        }

        .preview-img-wrapper {
            width: 100%;
            height: 180px;
            background: #f8fafc;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0.85rem;
            border-bottom: 1px solid #f1f5f9;
        }

        .preview-img-wrapper img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }

        .preview-card-body {
            padding: 1rem;
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
        }

        .preview-card-body h3 {
            font-size: 1rem;
            color: var(--text-primary);
            font-weight: 700;
            text-transform: capitalize;
        }

        .preview-loc {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.75rem;
            font-weight: 600;
            color: var(--olfu-green);
            background: var(--olfu-light);
            padding: 4px 9px;
            border-radius: 20px;
            width: fit-content;
        }

        /* Modals and 16px mobile-safe form inputs */
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.55);
            backdrop-filter: blur(3px);
            z-index: 2000;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            cursor: pointer;
        }

        .modal-card {
            background: #ffffff;
            border-radius: 16px;
            padding: 1.8rem 1.35rem;
            width: 100%;
            max-width: 480px;
            max-height: 88dvh;
            overflow-y: auto;
            position: relative;
            box-shadow: 0 20px 45px rgba(0,0,0,0.2);
            cursor: default;
        }

        .modal-close {
            position: absolute;
            top: 12px;
            right: 16px;
            font-size: 1.5rem;
            cursor: pointer;
            color: var(--text-secondary);
            padding: 2px 6px;
        }

        .detail-img-box {
            width: 100%;
            height: 200px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0.85rem;
            margin-bottom: 1rem;
        }

        .detail-img-box img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }

        .detail-meta-list {
            display: flex;
            flex-direction: column;
            gap: 0.6rem;
            font-size: 0.88rem;
            color: #334155;
        }

        .detail-meta-row {
            display: flex;
            justify-content: space-between;
            gap: 0.75rem;
            padding-bottom: 0.5rem;
            border-bottom: 1px solid #f1f5f9;
        }

        .detail-meta-label {
            font-weight: 700;
            color: var(--text-secondary);
            font-size: 0.78rem;
            text-transform: uppercase;
            flex-shrink: 0;
        }

        .detail-meta-val {
            font-weight: 700;
            color: var(--text-primary);
            text-align: right;
            word-break: break-word;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
            margin-bottom: 1rem;
        }

        .form-group label {
            font-size: 0.78rem;
            font-weight: 700;
            color: #334155;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .form-group input, .form-group select {
            padding: 0.75rem 0.85rem;
            border: 1.5px solid #cbd5e1;
            border-radius: 8px;
            font-size: 16px;
            outline: none;
            background: #ffffff;
            width: 100%;
        }

        .form-group input:focus, .form-group select:focus {
            border-color: var(--olfu-green);
        }

        /* Footer and mobile breakpoints */
        .dash-footer {
            background: #00331e;
            color: #cbd5e1;
            padding: 1.5rem 1rem calc(1.5rem + env(safe-area-inset-bottom));
            text-align: center;
            font-size: 0.78rem;
            border-top: 4px solid var(--olfu-green);
            margin-top: auto;
            width: 100%;
        }

        @media screen and (max-width: 650px) {
            .dash-container {
                margin-top: calc(4.8rem + env(safe-area-inset-top));
                padding: 0 0.85rem;
            }

            .metrics-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 0.75rem;
            }

            .metric-card {
                padding: 0.95rem;
                min-height: 98px;
            }

            .metric-value {
                font-size: 1.5rem;
            }

            .brand-campus, .brand-portal {
                display: none;
            }

            .brand-title {
                font-size: 1.08rem;
                letter-spacing: 0.5px;
            }

            .logo-circle {
                width: 38px;
                height: 38px;
            }

            .brand-logo {
                width: 28px;
                height: 28px;
            }

            .welcome-box {
                flex-direction: column;
                align-items: flex-start;
                padding: 1.1rem;
            }

            .btn-open-modal {
                width: 100%;
                text-align: center;
            }

            .dash-footer {
                padding: 1.2rem 0.8rem calc(1.2rem + env(safe-area-inset-bottom));
            }
        }
    </style>
</head>
<body>

    <header class="navbar">
        <div class="nav-container">
            <a href="dashboard.php" class="brand-link">
                <div class="logo-circle">
                    <img src="../../frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal" class="brand-logo">
                </div>
                <div class="brand-text">
                    <div class="brand-header-row">
                        <span class="brand-title">OLFU CUSTODIAN</span>
                        <span class="brand-campus">ANTIPOLO</span>
                    </div>
                    <span class="brand-portal">Security Console</span>
                </div>
            </a>

            <div class="nav-right-actions">
                <button class="burger-btn" onclick="openSidebar()" aria-label="Open Navigation Menu">
                    <span class="burger-bar"></span>
                    <span class="burger-bar"></span>
                    <span class="burger-bar"></span>
                </button>
            </div>
        </div>
    </header>

    <div id="sidebarOverlay" class="sidebar-overlay" onclick="closeSidebar()"></div>
    <aside id="sidebarDrawer" class="sidebar-drawer">
        <div class="sidebar-header">
            <h3>CUSTODIAN MENU</h3>
            <span class="sidebar-close" onclick="closeSidebar()">&times;</span>
        </div>

        <nav class="sidebar-links">
            <div class="sidebar-section-title">Console Navigation</div>
            <button type="button" onclick="showInventoryView(); closeSidebar();">
                <span>📦 Inventory Table</span>
            </button>
            <button type="button" class="sidebar-claims-btn" onclick="showApprovalsView(); closeSidebar();">
                <span>✅ Pending Approvals</span>
                <span class="counter-badge"><?php echo $total_pending_approvals; ?></span>
            </button>
            <button type="button" class="sidebar-claims-btn" onclick="showClaimsView(); closeSidebar();">
                <span>📩 Claim Requests</span>
                <span class="counter-badge"><?php echo $total_claims; ?></span>
            </button>
            <button type="button" onclick="showArchiveView(); closeSidebar();">
                <span>🗄️ Archived Items</span>
                <span class="counter-badge-neutral"><?php echo $total_archived; ?></span>
            </button>
            <button type="button" id="btnViewToggle" onclick="toggleDashboardView(); closeSidebar();">
                <span>👁️ Student Feed View</span>
            </button>

            <hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 0.6rem 0;">
            <div class="sidebar-section-title">Account</div>
            <a href="dashboard.php?action=logout" class="sidebar-logout-link">
                <span>🚪 Log Out </span>
            </a>
        </nav>

        <div style="margin-top: auto; padding-top: 1rem; border-top: 1px solid #e2e8f0; font-size: 0.8rem; color: #94a3b8; text-align: center;">
            OLFU Antipolo Security Office
        </div>
    </aside>

    <main class="dash-container">
        <section class="welcome-box" id="adminWelcomeBox">
            <div class="welcome-text">
                <h1 id="welcomeTitle">Campus Custodian &amp; Security Console</h1>
                <p id="welcomeDesc">Approve submitted reports, archive removed items, manage inventory records, and review incoming claim requests.</p>
            </div>
            <button class="btn-open-modal" onclick="openRegisterModal()">+ Register New Item</button>
        </section>

        <section class="metrics-grid" id="adminMetricsGrid">
            <div class="metric-card clickable-metric" onclick="showInventoryView()">
                <span class="metric-label">Live Feed Items</span>
                <div class="metric-value"><?php echo $total_items; ?></div>
            </div>
            <div class="metric-card clickable-metric" style="border-top-color: var(--olfu-gold);" onclick="showInventoryView()">
                <span class="metric-label">In Custody</span>
                <div class="metric-value" id="metricInCustody"><?php echo $in_custody_count; ?></div>
            </div>
            <div class="metric-card clickable-metric" style="border-top-color: #10b981;" onclick="showInventoryView()">
                <span class="metric-label">Claimed &amp; Returned</span>
                <div class="metric-value" style="color: #10b981;" id="metricClaimed"><?php echo $claimed_count; ?></div>
            </div>
            <div class="metric-card clickable-metric" style="border-top-color: #f59e0b;" onclick="showApprovalsView()">
                <span class="metric-label">Pending Post Approvals</span>
                <div class="metric-value" style="color: #d97706;"><?php echo $total_pending_approvals; ?></div>
            </div>
            <div class="metric-card clickable-metric" style="border-top-color: #ef4444;" onclick="showClaimsView()">
                <span class="metric-label">Student Claim Requests</span>
                <div class="metric-value" style="color: #dc2626;"><?php echo $total_claims; ?></div>
            </div>
            <div class="metric-card clickable-metric" style="border-top-color: #475569;" onclick="showArchiveView()">
                <span class="metric-label">Archived Items</span>
                <div class="metric-value" style="color: #334155;"><?php echo $total_archived; ?></div>
            </div>
        </section>

        <!-- Pending report approvals view -->
        <section class="table-card" id="viewApprovals" style="display: none; border-top: 4px solid #f59e0b;">
            <div class="table-header">
                <h2>Pending Report Approvals (Before Public Feed)</h2>
                <button type="button" class="btn-open-modal" style="padding: 0.45rem 1rem; font-size: 0.82rem;" onclick="showInventoryView()">
                    &larr; Back to Inventory
                </button>
            </div>

            <?php if (!empty($pending_approvals)): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Preview</th>
                            <th>Item &amp; Type</th>
                            <th>Location</th>
                            <th>Reported By</th>
                            <th style="text-align: right;">Decision</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending_approvals as $p_item): ?>
                            <tr>
                                <td>
                                    <img src="../../uploads/<?php echo htmlspecialchars($p_item['filename']); ?>"
                                         alt=""
                                         class="item-thumb"
                                         onclick="openItemDetailModal(this.dataset)"
                                         data-name="<?php echo htmlspecialchars($p_item['item_name'], ENT_QUOTES); ?>"
                                         data-type="<?php echo htmlspecialchars($p_item['report_type'], ENT_QUOTES); ?>"
                                         data-location="<?php echo htmlspecialchars($p_item['location'], ENT_QUOTES); ?>"
                                         data-reporter="<?php echo htmlspecialchars($p_item['reporter_name'], ENT_QUOTES); ?>"
                                         data-date="<?php echo htmlspecialchars($p_item['reported_dt'], ENT_QUOTES); ?>"
                                         data-status="PENDING APPROVAL"
                                         data-img="../../uploads/<?php echo htmlspecialchars($p_item['filename'], ENT_QUOTES); ?>">
                                </td>
                                <td>
                                    <span class="item-click-link"
                                          onclick="openItemDetailModal(this.dataset)"
                                          data-name="<?php echo htmlspecialchars($p_item['item_name'], ENT_QUOTES); ?>"
                                          data-type="<?php echo htmlspecialchars($p_item['report_type'], ENT_QUOTES); ?>"
                                          data-location="<?php echo htmlspecialchars($p_item['location'], ENT_QUOTES); ?>"
                                          data-reporter="<?php echo htmlspecialchars($p_item['reporter_name'], ENT_QUOTES); ?>"
                                          data-date="<?php echo htmlspecialchars($p_item['reported_dt'], ENT_QUOTES); ?>"
                                          data-status="PENDING APPROVAL"
                                          data-img="../../uploads/<?php echo htmlspecialchars($p_item['filename'], ENT_QUOTES); ?>">
                                        <?php echo htmlspecialchars($p_item['item_name']); ?>
                                    </span>
                                    <div>
                                        <span class="status-badge badge-pending" style="margin-top: 3px; cursor: default;">
                                            <?php echo htmlspecialchars($p_item['report_type']); ?> &bull; PENDING
                                        </span>
                                    </div>
                                </td>
                                <td style="color: var(--text-secondary);">
                                    📍 <?php echo htmlspecialchars($p_item['location']); ?>
                                </td>
                                <td style="font-size: 0.82rem; color: #334155;">
                                    <?php echo htmlspecialchars($p_item['reporter_name']); ?>
                                    <?php if ($p_item['reporter_email'] !== ''): ?>
                                        <div style="font-size: 0.75rem; color: var(--text-secondary);"><?php echo htmlspecialchars($p_item['reporter_email']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: right;">
                                    <div class="action-group" style="justify-content: flex-end;">
                                        <form method="POST" action="" style="display: inline;">
                                            <input type="hidden" name="filename" value="<?php echo htmlspecialchars($p_item['filename'], ENT_QUOTES); ?>">
                                            <input type="hidden" name="approval_action" value="approve">
                                            <button type="submit" class="btn-approve">✓ Approve</button>
                                        </form>
                                        <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Reject this report? It will not be published to the public feed.');">
                                            <input type="hidden" name="filename" value="<?php echo htmlspecialchars($p_item['filename'], ENT_QUOTES); ?>">
                                            <input type="hidden" name="approval_action" value="reject">
                                            <button type="submit" class="btn-delete">✕ Reject</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div style="padding: 3.5rem; text-align: center; color: var(--text-secondary);">
                    <p>No pending item reports waiting for approval.</p>
                </div>
            <?php endif; ?>
        </section>

        <!-- Default inventory management table view -->
        <section class="table-card" id="viewTable">
            <div class="table-header">
                <h2>Current Campus Belongings (Inventory Table)</h2>
            </div>

            <?php if (!empty($images)): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Preview</th>
                            <th>Item Name</th>
                            <th>Location</th>
                            <th>Status</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        foreach ($images as $img_item):
                            $fn = $img_item['filename'];
                            $resolved_name = $img_item['item_name'];
                            $display_location = $items_data[$fn]['location'] ?? $default_spots[crc32($fn) % count($default_spots)];
                            $current_status   = $items_data[$fn]['status'] ?? 'IN CUSTODY';
                            $is_claimed       = ($current_status === 'CLAIMED');
                        ?>
                            <tr>
                                <td>
                                    <img src="../../uploads/<?php echo htmlspecialchars($fn); ?>"
                                         alt=""
                                         class="item-thumb"
                                         onclick="openItemDetailModal(this.dataset)"
                                         data-name="<?php echo htmlspecialchars($resolved_name, ENT_QUOTES); ?>"
                                         data-type="<?php echo htmlspecialchars($img_item['report_type'], ENT_QUOTES); ?>"
                                         data-location="<?php echo htmlspecialchars($display_location, ENT_QUOTES); ?>"
                                         data-reporter="<?php echo htmlspecialchars($img_item['reporter_name'], ENT_QUOTES); ?>"
                                         data-date="<?php echo htmlspecialchars($img_item['reported_dt'], ENT_QUOTES); ?>"
                                         data-status="<?php echo htmlspecialchars($current_status, ENT_QUOTES); ?>"
                                         data-img="../../uploads/<?php echo htmlspecialchars($fn, ENT_QUOTES); ?>">
                                </td>
                                <td>
                                    <span class="item-click-link"
                                          onclick="openItemDetailModal(this.dataset)"
                                          data-name="<?php echo htmlspecialchars($resolved_name, ENT_QUOTES); ?>"
                                          data-type="<?php echo htmlspecialchars($img_item['report_type'], ENT_QUOTES); ?>"
                                          data-location="<?php echo htmlspecialchars($display_location, ENT_QUOTES); ?>"
                                          data-reporter="<?php echo htmlspecialchars($img_item['reporter_name'], ENT_QUOTES); ?>"
                                          data-date="<?php echo htmlspecialchars($img_item['reported_dt'], ENT_QUOTES); ?>"
                                          data-status="<?php echo htmlspecialchars($current_status, ENT_QUOTES); ?>"
                                          data-img="../../uploads/<?php echo htmlspecialchars($fn, ENT_QUOTES); ?>">
                                        <?php echo htmlspecialchars($resolved_name); ?>
                                    </span>
                                </td>
                                <td style="color: var(--text-secondary);">
                                    📍 <?php echo htmlspecialchars($display_location); ?>
                                </td>
                                <td>
                                    <button
                                        type="button"
                                        class="status-badge <?php echo $is_claimed ? 'badge-claimed' : 'badge-custody'; ?>"
                                        onclick="toggleItemStatus('<?php echo htmlspecialchars($fn, ENT_QUOTES); ?>', this)">
                                        <?php echo $is_claimed ? '✓ CLAIMED' : '⏳ IN CUSTODY'; ?>
                                    </button>
                                </td>
                                <td style="text-align: right;">
                                    <a href="dashboard.php?archive=<?php echo urlencode($fn); ?>"
                                       class="btn-archive"
                                       onclick="return confirm('Archive this item? It will be removed from the student feed but kept in the admin archive.');">
                                        Archive
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div style="padding: 3.5rem; text-align: center; color: var(--text-secondary);">
                    <p>No approved items currently logged in campus storage.</p>
                </div>
            <?php endif; ?>
        </section>

        <!-- Student claim requests table view -->
        <section class="table-card" id="viewClaims" style="display: none; border-top: 4px solid var(--olfu-gold);">
            <div class="table-header">
                <h2>Student Claim Requests (Database Feed)</h2>
                <button type="button" class="btn-open-modal" style="padding: 0.45rem 1rem; font-size: 0.82rem;" onclick="showInventoryView()">
                    &larr; Back to Inventory
                </button>
            </div>

            <?php if (!empty($claims_list)): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Student Email</th>
                            <th>Proof / Distinct Details</th>
                            <th>Submitted Date</th>
                            <th>Status</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($claims_list as $claim):
                            $is_approved = ($claim['claim_status'] === 'APPROVED');
                            $claim_item_title = (string) ($claim['item_name'] ?? 'Claimed Item');
                            $claim_key = strtolower(trim($claim_item_title));
                            $matched_item = $inventory_by_name[$claim_key] ?? null;

                            if ($matched_item === null && $claim_key !== '') {
                                foreach ($inventory_by_name as $inv_k => $inv_v) {
                                    if (strpos($inv_k, $claim_key) !== false || strpos($claim_key, $inv_k) !== false) {
                                        $matched_item = $inv_v;
                                        break;
                                    }
                                }
                            }

                            $modal_img = $matched_item['img_url'] ?? '';
                            $modal_type = $matched_item['report_type'] ?? 'CLAIM REQUEST';
                            $modal_loc = $matched_item['location'] ?? 'OLFU Antipolo Campus';
                            $modal_reporter = $matched_item['reporter_name'] ?? 'Campus Desk';
                            $modal_date = $matched_item['reported_dt'] ?? date('M d, Y - h:i A', strtotime((string) $claim['submitted_at']));
                            $modal_status = $matched_item['status'] ?? strtoupper((string) $claim['claim_status']);
                        ?>
                            <tr>
                                <td>
                                    <div class="item-cell-group">
                                        <?php if ($modal_img !== ''): ?>
                                            <img src="<?php echo htmlspecialchars($modal_img, ENT_QUOTES); ?>"
                                                 alt="<?php echo htmlspecialchars($claim_item_title, ENT_QUOTES); ?>"
                                                 class="item-thumb"
                                                 title="Click to view full item photo &amp; details"
                                                 onclick="openItemDetailModal(this.dataset)"
                                                 data-name="<?php echo htmlspecialchars($claim_item_title, ENT_QUOTES); ?>"
                                                 data-type="<?php echo htmlspecialchars($modal_type, ENT_QUOTES); ?>"
                                                 data-location="<?php echo htmlspecialchars($modal_loc, ENT_QUOTES); ?>"
                                                 data-reporter="<?php echo htmlspecialchars($modal_reporter, ENT_QUOTES); ?>"
                                                 data-date="<?php echo htmlspecialchars($modal_date, ENT_QUOTES); ?>"
                                                 data-status="<?php echo htmlspecialchars($modal_status, ENT_QUOTES); ?>"
                                                 data-img="<?php echo htmlspecialchars($modal_img, ENT_QUOTES); ?>">
                                        <?php else: ?>
                                            <span class="item-thumb-placeholder" title="No uploaded photo matched for this item">📦</span>
                                        <?php endif; ?>

                                        <?php if ($modal_img !== ''): ?>
                                            <span class="item-click-link"
                                                  style="color: var(--olfu-green);"
                                                  onclick="openItemDetailModal(this.dataset)"
                                                  data-name="<?php echo htmlspecialchars($claim_item_title, ENT_QUOTES); ?>"
                                                  data-type="<?php echo htmlspecialchars($modal_type, ENT_QUOTES); ?>"
                                                  data-location="<?php echo htmlspecialchars($modal_loc, ENT_QUOTES); ?>"
                                                  data-reporter="<?php echo htmlspecialchars($modal_reporter, ENT_QUOTES); ?>"
                                                  data-date="<?php echo htmlspecialchars($modal_date, ENT_QUOTES); ?>"
                                                  data-status="<?php echo htmlspecialchars($modal_status, ENT_QUOTES); ?>"
                                                  data-img="<?php echo htmlspecialchars($modal_img, ENT_QUOTES); ?>">
                                                <?php echo htmlspecialchars($claim_item_title); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="font-weight: 700; color: var(--olfu-green);">
                                                <?php echo htmlspecialchars($claim_item_title); ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <a href="mailto:<?php echo htmlspecialchars($claim['student_email']); ?>" style="color: #2563eb; text-decoration: none; font-weight: 600;">
                                        <?php echo htmlspecialchars($claim['student_email']); ?>
                                    </a>
                                </td>
                                <td style="max-width: 320px; line-height: 1.4; color: #334155;">
                                    <?php echo nl2br(htmlspecialchars($claim['proof_details'])); ?>
                                </td>
                                <td style="color: var(--text-secondary); font-size: 0.85rem;">
                                    <?php echo date('M d, Y - h:i A', strtotime($claim['submitted_at'])); ?>
                                </td>
                                <td>
                                    <button
                                        type="button"
                                        class="status-badge <?php echo $is_approved ? 'badge-claimed' : 'badge-pending'; ?>"
                                        onclick="toggleClaimStatus(<?php echo $claim['id']; ?>, this)">
                                        <?php echo $is_approved ? '✓ APPROVED' : '⏳ PENDING'; ?>
                                    </button>
                                </td>
                                <td style="text-align: right;">
                                    <a href="dashboard.php?delete_claim=<?php echo $claim['id']; ?>"
                                       class="btn-delete"
                                       onclick="return confirm('Are you sure you want to remove this claim record?');">
                                        Remove
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div style="padding: 3.5rem; text-align: center; color: var(--text-secondary);">
                    <p>No student claim requests submitted yet.</p>
                </div>
            <?php endif; ?>
        </section>

        <!-- Archived items view -->
        <section class="table-card" id="viewArchive" style="display: none; border-top: 4px solid #475569;">
            <div class="table-header">
                <h2>Archived Belongings (Hidden from Student Feed)</h2>
                <button type="button" class="btn-open-modal" style="padding: 0.45rem 1rem; font-size: 0.82rem;" onclick="showInventoryView()">
                    &larr; Back to Inventory
                </button>
            </div>

            <?php if (!empty($archived_items)): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Preview</th>
                            <th>Item Name</th>
                            <th>Location</th>
                            <th>Archived Date</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($archived_items as $arch_item): ?>
                            <tr>
                                <td>
                                    <img src="../../uploads/<?php echo htmlspecialchars($arch_item['filename']); ?>"
                                         alt=""
                                         class="item-thumb"
                                         onclick="openItemDetailModal(this.dataset)"
                                         data-name="<?php echo htmlspecialchars($arch_item['item_name'], ENT_QUOTES); ?>"
                                         data-type="<?php echo htmlspecialchars($arch_item['report_type'], ENT_QUOTES); ?>"
                                         data-location="<?php echo htmlspecialchars($arch_item['location'], ENT_QUOTES); ?>"
                                         data-reporter="<?php echo htmlspecialchars($arch_item['reporter_name'], ENT_QUOTES); ?>"
                                         data-date="<?php echo htmlspecialchars($arch_item['reported_dt'], ENT_QUOTES); ?>"
                                         data-status="ARCHIVED"
                                         data-img="../../uploads/<?php echo htmlspecialchars($arch_item['filename'], ENT_QUOTES); ?>">
                                </td>
                                <td>
                                    <span class="item-click-link"
                                          onclick="openItemDetailModal(this.dataset)"
                                          data-name="<?php echo htmlspecialchars($arch_item['item_name'], ENT_QUOTES); ?>"
                                          data-type="<?php echo htmlspecialchars($arch_item['report_type'], ENT_QUOTES); ?>"
                                          data-location="<?php echo htmlspecialchars($arch_item['location'], ENT_QUOTES); ?>"
                                          data-reporter="<?php echo htmlspecialchars($arch_item['reporter_name'], ENT_QUOTES); ?>"
                                          data-date="<?php echo htmlspecialchars($arch_item['reported_dt'], ENT_QUOTES); ?>"
                                          data-status="ARCHIVED"
                                          data-img="../../uploads/<?php echo htmlspecialchars($arch_item['filename'], ENT_QUOTES); ?>">
                                        <?php echo htmlspecialchars($arch_item['item_name']); ?>
                                    </span>
                                    <div>
                                        <span class="status-badge badge-archived" style="margin-top: 3px; cursor: default;">
                                            🗄️ ARCHIVED
                                        </span>
                                    </div>
                                </td>
                                <td style="color: var(--text-secondary);">
                                    📍 <?php echo htmlspecialchars($arch_item['location']); ?>
                                </td>
                                <td style="color: var(--text-secondary); font-size: 0.82rem;">
                                    <?php echo htmlspecialchars($arch_item['archived_dt']); ?>
                                </td>
                                <td style="text-align: right;">
                                    <a href="dashboard.php?restore=<?php echo urlencode($arch_item['filename']); ?>"
                                       class="btn-approve"
                                       onclick="return confirm('Restore this item back to active inventory and student feed?');">
                                        ↺ Restore
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div style="padding: 3.5rem; text-align: center; color: var(--text-secondary);">
                    <p>No archived items in custody records.</p>
                </div>
            <?php endif; ?>
        </section>

        <!-- Public student feed preview cards view -->
        <section class="preview-section" id="viewPreview">
            <div class="preview-header">
                <div>
                    <h2>Public Student Feed View</h2>
                    <p>Click any item picture to view when it was reported and its full details.</p>
                </div>
                <button type="button" class="btn-open-modal" style="padding: 0.45rem 1rem; font-size: 0.82rem;" onclick="showInventoryView()">
                    &larr; Back to Admin Inventory
                </button>
            </div>

            <?php if (!empty($images)): ?>
                <div class="items-grid">
                    <?php
                    foreach ($images as $img_item):
                        $fn = $img_item['filename'];
                        $resolved_name = $img_item['item_name'];
                        $display_location = $items_data[$fn]['location'] ?? $default_spots[crc32($fn) % count($default_spots)];
                        $current_status   = $items_data[$fn]['status'] ?? 'IN CUSTODY';
                        $is_claimed       = ($current_status === 'CLAIMED');
                    ?>
                        <article class="preview-card"
                                 onclick="openItemDetailModal(this.dataset)"
                                 data-name="<?php echo htmlspecialchars($resolved_name, ENT_QUOTES); ?>"
                                 data-type="<?php echo htmlspecialchars($img_item['report_type'], ENT_QUOTES); ?>"
                                 data-location="<?php echo htmlspecialchars($display_location, ENT_QUOTES); ?>"
                                 data-reporter="<?php echo htmlspecialchars($img_item['reporter_name'], ENT_QUOTES); ?>"
                                 data-date="<?php echo htmlspecialchars($img_item['reported_dt'], ENT_QUOTES); ?>"
                                 data-status="<?php echo htmlspecialchars($current_status, ENT_QUOTES); ?>"
                                 data-img="../../uploads/<?php echo htmlspecialchars($fn, ENT_QUOTES); ?>">
                            <span class="preview-badge <?php echo $is_claimed ? 'badge-claimed-tag' : 'badge-lost-tag'; ?>" id="tag-<?php echo md5($fn); ?>">
                                <?php echo $is_claimed ? 'CLAIMED' : 'LOST'; ?>
                            </span>
                            <div class="preview-img-wrapper">
                                <img src="../../uploads/<?php echo htmlspecialchars($fn); ?>" alt="<?php echo htmlspecialchars($resolved_name); ?>">
                            </div>
                            <div class="preview-card-body">
                                <h3><?php echo htmlspecialchars($resolved_name); ?></h3>
                                <div class="preview-loc">
                                    <span>📍</span>
                                    <span><?php echo htmlspecialchars($display_location); ?></span>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p style="text-align: center; color: var(--text-secondary); padding: 2rem;">No approved items currently available in the public feed.</p>
            <?php endif; ?>
        </section>
    </main>

    <!-- Item details and reported date modal -->
    <div id="itemDetailModal" class="modal-overlay" onclick="if (event.target === this) closeItemDetailModal()">
        <div class="modal-card">
            <span class="modal-close" onclick="closeItemDetailModal()">&times;</span>
            <h2 id="detailItemName" style="color: var(--olfu-green); font-size: 1.2rem; margin-bottom: 0.75rem; text-transform: capitalize;">Item Details</h2>

            <div class="detail-img-box">
                <img id="detailItemImg" src="" alt="Item Photo">
            </div>

            <div class="detail-meta-list">
                <div class="detail-meta-row">
                    <span class="detail-meta-label">Reported Date</span>
                    <span class="detail-meta-val" id="detailReportedDate">-</span>
                </div>
                <div class="detail-meta-row">
                    <span class="detail-meta-label">Report Type</span>
                    <span class="detail-meta-val" id="detailReportType">-</span>
                </div>
                <div class="detail-meta-row">
                    <span class="detail-meta-label">Location</span>
                    <span class="detail-meta-val" id="detailLocation">-</span>
                </div>
                <div class="detail-meta-row">
                    <span class="detail-meta-label">Reported By</span>
                    <span class="detail-meta-val" id="detailReporter">-</span>
                </div>
                <div class="detail-meta-row" style="border-bottom: none; padding-bottom: 0;">
                    <span class="detail-meta-label">Custody Status</span>
                    <span class="detail-meta-val" id="detailStatus">-</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Custodian quick-register item modal -->
    <div id="registerModal" class="modal-overlay" onclick="if (event.target === this) closeRegisterModal()">
        <div class="modal-card">
            <span class="modal-close" onclick="closeRegisterModal()">&times;</span>
            <h2 style="color: var(--olfu-green); font-size: 1.2rem; margin-bottom: 0.3rem;">Log New Belonging</h2>
            <p style="font-size: 0.82rem; color: var(--text-secondary); margin-bottom: 1.2rem;">Add an item directly to the active inventory feed.</p>

            <form method="POST" action="" enctype="multipart/form-data">
                <input type="hidden" name="quick_report" value="1">

                <div class="form-group">
                    <label>Item Name / Title</label>
                    <input type="text" name="item_name" placeholder="e.g. Tumbler, Wallet, Laptop..." required>
                </div>

                <div class="form-group">
                    <label>Campus Facility / Location</label>
                    <select name="building" onchange="toggleAdminCustomBuilding(this.value)" required>
                        <option value="Vicente M. Santos Bldg (VMS)">Vicente M. Santos Bldg (VMS)</option>
                        <option value="Juliet Santos Bldg (JSB)">Juliet Santos Bldg (JSB)</option>
                        <option value="St. John the Baptist Hall (SJBH)">St. John the Baptist Hall (SJBH)</option>
                        <option value="St. Catherine Hall (SCH)">St. Catherine Hall (SCH)</option>
                        <option value="San Pedro Calungsod Bldg (SPCB)">San Pedro Calungsod Bldg (SPCB)</option>
                        <option value="Athletics & Gym Center">Athletics &amp; Gym Center</option>
                        <option value="University Canteen">University Canteen / Food Court</option>
                        <option value="Main Gate Guard House">Main Gate Guard House</option>
                        <option value="Others">Others (Please specify)</option>
                    </select>
                </div>

                <div class="form-group" id="adminCustomBuildingGroup" style="display: none;">
                    <label>Specify Facility / Area</label>
                    <input type="text" id="admin_custom_building" name="custom_building" placeholder="e.g. Student Lounge, Parking Lot, Oval...">
                </div>

                <div class="form-group">
                    <label>Item Photo</label>
                    <input type="file" name="item_image" accept="image/*" required>
                </div>

                <button type="submit" class="btn-open-modal" style="width: 100%; margin-top: 0.5rem;">Upload &amp; Log Item</button>
            </form>
        </div>
    </div>

    <footer class="dash-footer">
        Our Lady of Fatima University &bull; Antipolo Campus Security &amp; Facilities Custody Management
    </footer>

    <script>
        // Track active dashboard section
        let currentView = 'table';

        function openSidebar() {
            document.getElementById('sidebarDrawer').classList.add('active');
            document.getElementById('sidebarOverlay').classList.add('active');
        }

        function closeSidebar() {
            document.getElementById('sidebarDrawer').classList.remove('active');
            document.getElementById('sidebarOverlay').classList.remove('active');
        }

        function hideAllSections() {
            document.getElementById('viewTable').style.display = 'none';
            document.getElementById('viewPreview').style.display = 'none';
            document.getElementById('viewClaims').style.display = 'none';
            document.getElementById('viewApprovals').style.display = 'none';
            document.getElementById('viewArchive').style.display = 'none';
        }

        function setAdminChromeVisible(isVisible) {
            const displayVal = isVisible ? '' : 'none';
            const welcomeEl = document.getElementById('adminWelcomeBox');
            const metricsEl = document.getElementById('adminMetricsGrid');
            if (welcomeEl) welcomeEl.style.display = displayVal;
            if (metricsEl) metricsEl.style.display = displayVal;
        }

        function toggleDashboardView() {
            const previewView = document.getElementById('viewPreview');
            hideAllSections();

            if (currentView !== 'preview') {
                setAdminChromeVisible(false);
                previewView.style.display = 'block';
                currentView = 'preview';
            } else {
                setAdminChromeVisible(true);
                document.getElementById('viewTable').style.display = 'block';
                currentView = 'table';
            }
        }

        function showApprovalsView() {
            setAdminChromeVisible(true);
            hideAllSections();
            document.getElementById('viewApprovals').style.display = 'block';
            currentView = 'approvals';
        }

        function showClaimsView() {
            setAdminChromeVisible(true);
            hideAllSections();
            document.getElementById('viewClaims').style.display = 'block';
            currentView = 'claims';
        }

        function showArchiveView() {
            setAdminChromeVisible(true);
            hideAllSections();
            document.getElementById('viewArchive').style.display = 'block';
            currentView = 'archive';
        }

        function showInventoryView() {
            setAdminChromeVisible(true);
            hideAllSections();
            document.getElementById('viewTable').style.display = 'block';
            currentView = 'table';
        }

        function openItemDetailModal(dataset) {
            if (!dataset) return;
            document.getElementById('detailItemName').textContent = dataset.name || 'Item Details';
            document.getElementById('detailItemImg').src = dataset.img || '';
            document.getElementById('detailReportedDate').textContent = dataset.date || 'Date not recorded';
            document.getElementById('detailReportType').textContent = dataset.type || 'LOST';
            document.getElementById('detailLocation').textContent = dataset.location || 'OLFU Antipolo Campus';
            document.getElementById('detailReporter').textContent = dataset.reporter || 'Campus Desk';
            document.getElementById('detailStatus').textContent = dataset.status || 'IN CUSTODY';
            document.getElementById('itemDetailModal').style.display = 'flex';
        }

        function closeItemDetailModal() {
            document.getElementById('itemDetailModal').style.display = 'none';
        }

        function toggleAdminCustomBuilding(val) {
            const group = document.getElementById('adminCustomBuildingGroup');
            const input = document.getElementById('admin_custom_building');
            if (val === 'Others') {
                group.style.display = 'flex';
                input.required = true;
                input.focus();
            } else {
                group.style.display = 'none';
                input.required = false;
                input.value = '';
            }
        }

        function toggleItemStatus(filename, btnElement) {
            const formData = new FormData();
            formData.append('ajax_toggle', '1');
            formData.append('filename', filename);

            fetch('dashboard.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (data.new_status === 'CLAIMED') {
                        btnElement.className = 'status-badge badge-claimed';
                        btnElement.innerHTML = '✓ CLAIMED';
                    } else {
                        btnElement.className = 'status-badge badge-custody';
                        btnElement.innerHTML = '⏳ IN CUSTODY';
                    }

                    const previewBadge = document.getElementById('tag-' + data.badge_id);
                    if (previewBadge) {
                        if (data.new_status === 'CLAIMED') {
                            previewBadge.className = 'preview-badge badge-claimed-tag';
                            previewBadge.innerText = 'CLAIMED';
                        } else {
                            previewBadge.className = 'preview-badge badge-lost-tag';
                            previewBadge.innerText = 'LOST';
                        }
                    }

                    document.getElementById('metricInCustody').innerText = data.in_custody;
                    document.getElementById('metricClaimed').innerText = data.claimed;
                }
            })
            .catch(err => console.error('Status toggle failed:', err));
        }

        function toggleClaimStatus(claimId, btnElement) {
            const formData = new FormData();
            formData.append('ajax_claim_status', '1');
            formData.append('claim_id', claimId);

            fetch('dashboard.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (data.new_status === 'APPROVED') {
                        btnElement.className = 'status-badge badge-claimed';
                        btnElement.innerHTML = '✓ APPROVED';
                    } else {
                        btnElement.className = 'status-badge badge-pending';
                        btnElement.innerHTML = '⏳ PENDING';
                    }

                    if (data.in_custody !== undefined) {
                        document.getElementById('metricInCustody').innerText = data.in_custody;
                    }
                    if (data.claimed !== undefined) {
                        document.getElementById('metricClaimed').innerText = data.claimed;
                    }
                }
            })
            .catch(err => console.error('Claim toggle failed:', err));
        }

        function openRegisterModal() {
            document.getElementById('registerModal').style.display = 'flex';
        }

        function closeRegisterModal() {
            document.getElementById('registerModal').style.display = 'none';
        }

        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                const sidebarDrawer = document.getElementById('sidebarDrawer');
                if (sidebarDrawer && sidebarDrawer.classList.contains('active')) {
                    closeSidebar();
                }
                closeItemDetailModal();
                closeRegisterModal();
            }
        });

        // Open requested section from query string on initial load
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('view') === 'claims') {
            showClaimsView();
        } else if (urlParams.get('view') === 'approvals') {
            showApprovalsView();
        } else if (urlParams.get('view') === 'archive') {
            showArchiveView();
        }
    </script>
</body>
</html>