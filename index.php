<?php
// Session and authentication setup
date_default_timezone_set('Asia/Manila');
session_start();

$is_admin = !empty($_SESSION['admin_logged_in']);
$is_student = isset($_SESSION['user_id']) || isset($_SESSION['user_email']);
$is_logged_in = $is_admin || $is_student;

$current_user_id = $_SESSION['user_id'] ?? null;
$current_user_email = trim((string) ($_SESSION['user_email'] ?? ''));
$session_reported_files = $_SESSION['my_reported_files'] ?? [];
if (!is_array($session_reported_files)) {
    $session_reported_files = [];
}

// User display name and initials
if ($is_admin) {
    $user_display = 'Custodian';
    $first_name = 'Custodian';
    $user_initials = 'CA';
} elseif ($is_student) {
    $user_display = trim((string) ($_SESSION['user_name'] ?? 'Student'));
    $name_parts = array_values(array_filter(explode(' ', $user_display)));
    $first_name = $name_parts[0] ?? 'Student';

    if (count($name_parts) >= 2) {
        $first_initial = substr($name_parts[0], 0, 1);
        $last_initial = substr(end($name_parts), 0, 1);
        $user_initials = strtoupper($first_initial . $last_initial);
    } else {
        $user_initials = strtoupper(substr($first_name, 0, 2));
    }
} else {
    $user_display = null;
    $first_name = '';
    $user_initials = '';
}

// Load JSON item metadata and status files
$data_file = __DIR__ . '/backend/admin/item_data.json';
$status_file = __DIR__ . '/backend/admin/item_status.json';
$items_data = file_exists($data_file) ? (json_decode(file_get_contents($data_file), true) ?: []) : [];
$status_data = file_exists($status_file) ? (json_decode(file_get_contents($status_file), true) ?: []) : [];

$my_reports = [];
$my_claims = [];
$owned_filenames = [];
$user_claimed_items = [];
$pending_claim_ids = [];

// Load user reports and database claim records
if ($is_logged_in) {
    // Database connection lookup for user claims
    $db_candidates = [
        __DIR__ . '/backend/db.php',
        __DIR__ . '/backend/config/db.php',
        __DIR__ . '/backend/login/database.php',
        __DIR__ . '/config/db.php',
        __DIR__ . '/db.php'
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

    if (isset($conn) && $conn instanceof mysqli && !$conn->connect_error) {
        $cols_res = @$conn->query("SHOW COLUMNS FROM claims");
        if ($cols_res) {
            $cols = [];
            while ($c = $cols_res->fetch_assoc()) {
                $cols[] = strtolower((string) $c['Field']);
            }

            $where_parts = [];
            $params = [];
            $types = '';

            if ($current_user_id !== null && in_array('user_id', $cols, true)) {
                $where_parts[] = "user_id = ?";
                $params[] = $current_user_id;
                $types .= 'i';
            }
            if ($current_user_email !== '') {
                foreach (['user_email', 'email', 'claimant_email', 'student_email'] as $ecol) {
                    if (in_array($ecol, $cols, true)) {
                        $where_parts[] = "$ecol = ?";
                        $params[] = $current_user_email;
                        $types .= 's';
                    }
                }
            }
            if ($user_display !== null) {
                foreach (['user_name', 'claimant_name', 'student_name'] as $ncol) {
                    if (in_array($ncol, $cols, true)) {
                        $where_parts[] = "$ncol = ?";
                        $params[] = $user_display;
                        $types .= 's';
                    }
                }
            }

            if (!empty($where_parts)) {
                $order_col = in_array('created_at', $cols, true) ? 'created_at' : (in_array('id', $cols, true) ? 'id' : '');
                $sql = "SELECT * FROM claims WHERE (" . implode(' OR ', $where_parts) . ")" . ($order_col ? " ORDER BY $order_col DESC" : "");
                $stmt = $conn->prepare($sql);
                if ($stmt) {
                    if ($types !== '') {
                        $stmt->bind_param($types, ...$params);
                    }
                    if ($stmt->execute()) {
                        $res = $stmt->get_result();
                        while ($row = $res->fetch_assoc()) {
                            $claim_id_val = isset($row['id']) ? (int) $row['id'] : 0;
                            $item_val = (string) ($row['item_name'] ?? $row['item'] ?? $row['item_title'] ?? 'Claimed Item');
                            $status_val = strtoupper(trim((string) ($row['status'] ?? $row['claim_status'] ?? 'PENDING')));
                            $loc_val = $row['location'] ?? $row['building'] ?? 'Main Security Desk (Gate 1)';
                            $proof_val = $row['proof_details'] ?? $row['description'] ?? $row['notes'] ?? '';
                            $date_raw = $row['created_at'] ?? $row['submitted_at'] ?? $row['date_claimed'] ?? null;
                            $date_lbl = (!empty($date_raw) && strtotime((string) $date_raw) !== false)
                                ? date('M j, Y • g:i A', strtotime((string) $date_raw))
                                : 'Logged in system';

                            // Ignore rejected and cancelled claims so the user can re-claim if still available
                            $normalized_item = strtolower(trim($item_val));
                            if ($normalized_item !== '' && !in_array($status_val, ['REJECTED', 'CANCELLED'], true)) {
                                $user_claimed_items[$normalized_item] = $status_val;
                                if ($status_val === 'PENDING' && $claim_id_val > 0 && !isset($pending_claim_ids[$normalized_item])) {
                                    $pending_claim_ids[$normalized_item] = $claim_id_val;
                                }
                            }

                            $my_claims[] = [
                                'id' => $claim_id_val,
                                'item_name' => $item_val,
                                'status' => $status_val,
                                'location' => (string) $loc_val,
                                'date_label' => $date_lbl,
                                'notes' => (string) $proof_val,
                                'claim_url' => 'backend/claim_item.php?item=' . urlencode($item_val)
                            ];
                        }
                    }
                    $stmt->close();
                }
            }
        }
    }

    // Build list of reports owned by the active user
    foreach ($items_data as $fname => $meta) {
        if (!is_array($meta)) {
            continue;
        }
        $fname_str = (string) $fname;
        $approval_state = strtolower((string) ($meta['approval_status'] ?? 'approved'));
        if ($approval_state === 'rejected' || $approval_state === 'archived' || !empty($meta['is_archived'])) {
            continue;
        }

        $report_type = strtoupper((string) ($meta['report_type'] ?? 'LOST'));
        $meta_email = trim((string) ($meta['email'] ?? $meta['reporter_email'] ?? $meta['submitted_by_email'] ?? ''));
        $meta_name = trim((string) ($meta['reporter_name'] ?? $meta['submitted_by'] ?? ''));
        $meta_uid = $meta['user_id'] ?? null;

        $matches_user = (
            ($current_user_id !== null && $meta_uid !== null && (string) $meta_uid === (string) $current_user_id)
            || ($current_user_email !== '' && $meta_email !== '' && strcasecmp($meta_email, $current_user_email) === 0)
            || ($user_display !== null && $meta_name !== '' && strcasecmp($meta_name, $user_display) === 0)
            || in_array($fname_str, $session_reported_files, true)
        );

        if ($matches_user) {
            $owned_filenames[] = $fname_str;
            $clean_title = ucwords(str_replace('_', ' ', preg_replace('/^\d+_/', '', pathinfo($fname_str, PATHINFO_FILENAME))));
            $resolved_item_name = (string) ($meta['item_name'] ?? $clean_title);
            $img_candidate = __DIR__ . '/uploads/' . $fname_str;
            $img_web_path = file_exists($img_candidate) ? ('uploads/' . $fname_str) : '';
            $raw_date = $meta['submitted_at'] ?? $meta['date_submitted'] ?? $meta['created_at'] ?? null;

            if (!empty($raw_date) && strtotime((string) $raw_date) !== false) {
                $formatted_date = date('M j, Y • g:i A', strtotime((string) $raw_date));
            } elseif (file_exists($img_candidate) && filemtime($img_candidate) !== false) {
                $formatted_date = date('M j, Y • g:i A', filemtime($img_candidate));
            } else {
                $formatted_date = 'Submitted on record';
            }

            if ($approval_state === 'pending') {
                $effective_status = 'PENDING APPROVAL';
            } else {
                $effective_status = $status_data[$fname_str] ?? ($meta['status'] ?? 'IN CUSTODY');
            }

            $my_reports[] = [
                'filename' => $fname_str,
                'item_name' => $resolved_item_name,
                'report_type' => $report_type,
                'location' => $meta['location'] ?? 'OLFU Antipolo Campus',
                'status' => strtoupper((string) $effective_status),
                'date_label' => $formatted_date,
                'notes' => $meta['description'] ?? $meta['remarks'] ?? '',
                'img_url' => $img_web_path,
                'is_approved' => ($approval_state === 'approved'),
                'claim_url' => 'backend/claim_item.php?item=' . urlencode($resolved_item_name)
            ];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- Document metadata and title -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>OLFU Antipolo - Lost & Found Portal</title>

    <style>
        /* Theme variables and base reset */
        :root {
            --olfu-green: #005a36;
            --olfu-hover: #004428;
            --olfu-light: #e8f5e9;
            --olfu-gold: #f4c430;
            --lost-color: #d9383a;
            --found-color: #15803d;
            --bg: #f5f7f6;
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
            background-color: var(--bg);
            color: var(--text-primary);
            min-height: 100vh;
        }

        /* Glass panel and badge styles */
        .glass-panel {
            background: rgba(255, 255, 255, 0.94) !important;
            backdrop-filter: blur(14px) saturate(180%);
            -webkit-backdrop-filter: blur(14px) saturate(180%);
            border: 1px solid rgba(226, 232, 240, 0.9) !important;
            box-shadow: 0 6px 24px rgba(15, 23, 42, 0.05) !important;
        }

        .glass-badge {
            background: rgba(255, 255, 255, 0.16);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
            border: 1px solid rgba(255, 255, 255, 0.35);
            color: #ffffff;
        }

        /* Top navigation bar and brand link */
        .navbar {
            background: linear-gradient(135deg, rgba(1, 88, 25, 0.98) 0%, rgba(4, 109, 9, 0.99) 100%);
            padding: calc(0.75rem + env(safe-area-inset-top)) 0 0.75rem;
            box-shadow: 0 4px 15px rgba(0,0,0,0.15);
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 1000;
            width: 100%;
            transition: all 0.2s ease;
        }

        .nav-container {
            max-width: 1140px;
            margin: auto;
            padding: 0 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.65rem;
        }

        .brand-link {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            min-width: 0;
            flex: 1 1 auto;
        }

        .logo-circle {
            width: 46px;
            height: 46px;
            background: #ffffff;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 10px rgba(0,0,0,0.25);
            border: 2px solid var(--olfu-gold);
            overflow: hidden;
            flex-shrink: 0;
            transition: all 0.2s ease;
        }

        .brand-logo {
            width: 36px;
            height: 36px;
            object-fit: contain;
            transition: all 0.2s ease;
        }

        .brand-text-group {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }

        .brand-stacked {
            display: flex;
            flex-direction: column;
            gap: 3px;
            min-width: 0;
        }

        .brand-line-top {
            font-family: "Times New Roman", Times, Georgia, serif;
            font-size: 1.04rem;
            font-weight: 500;
            letter-spacing: 1.1px;
            color: #ffffff;
            line-height: 1.05;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .brand-line-bottom {
            font-family: "Times New Roman", Times, Georgia, serif;
            font-size: 1.04rem;
            font-weight: 700;
            letter-spacing: 2.8px;
            color: #ffffff;
            line-height: 1;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .brand-divider {
            color: rgba(255, 255, 255, 0.4);
            font-size: 1.1rem;
            font-weight: 300;
        }

        .brand-campus {
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 1px;
            color: var(--olfu-gold);
            text-transform: uppercase;
            white-space: nowrap;
        }

        /* User profile chip and dropdown menu */
        .nav-right {
            display: flex;
            align-items: center;
            gap: 0.55rem;
            flex-shrink: 0;
            position: relative;
        }

        .user-menu-wrapper {
            position: relative;
        }

        .user-greeting-chip {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.3);
            padding: 5px 12px 5px 5px;
            border-radius: 20px;
            color: #ffffff;
            cursor: pointer;
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease, border-color 0.2s ease, box-shadow 0.22s ease;
        }

        .user-greeting-chip:hover {
            background: rgba(255, 255, 255, 0.25);
            border-color: var(--olfu-gold);
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.16);
        }

        .user-greeting-chip:active {
            transform: scale(0.97);
        }

        .user-avatar-circle {
            width: 26px;
            height: 26px;
            background: var(--olfu-gold);
            color: #004428;
            font-weight: 800;
            font-size: 0.72rem;
            letter-spacing: 0.5px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 2px 4px rgba(0,0,0,0.15);
            flex-shrink: 0;
            transition: transform 0.25s cubic-bezier(0.22, 1, 0.36, 1);
        }

        .user-greeting-chip:hover .user-avatar-circle {
            transform: scale(1.06);
        }

        .user-name-title {
            font-size: 0.86rem;
            font-weight: 700;
            color: #ffffff;
            white-space: nowrap;
            letter-spacing: 0.2px;
        }

        .user-chevron {
            font-size: 0.7rem;
            opacity: 0.85;
            transition: transform 0.24s cubic-bezier(0.22, 1, 0.36, 1);
        }

        .user-greeting-chip.open .user-chevron {
            transform: rotate(180deg);
        }

        @keyframes dropdownReveal {
            from {
                opacity: 0;
                transform: translateY(-6px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .user-dropdown-menu {
            position: absolute;
            top: calc(100% + 8px);
            right: 0;
            min-width: 220px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.16);
            padding: 0.45rem;
            display: none;
            flex-direction: column;
            gap: 0.2rem;
            z-index: 1500;
            transform-origin: top right;
        }

        .user-dropdown-menu.active {
            display: flex;
            animation: dropdownReveal 0.2s cubic-bezier(0.22, 1, 0.36, 1) forwards;
        }

        .user-dropdown-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 0.65rem 0.75rem;
            border-radius: 8px;
            text-decoration: none;
            font-size: 0.84rem;
            font-weight: 600;
            color: var(--text-primary);
            background: transparent;
            border: none;
            width: 100%;
            text-align: left;
            cursor: pointer;
            transition: transform 0.18s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.18s ease, color 0.18s ease;
        }

        .user-dropdown-item:hover {
            background: var(--olfu-light);
            color: var(--olfu-green);
            transform: translateX(3px);
        }

        .user-dropdown-item:active {
            transform: scale(0.98) translateX(2px);
        }

        .user-dropdown-divider {
            height: 1px;
            background: #f1f5f9;
            margin: 0.25rem 0.4rem;
        }

        .user-dropdown-item.logout-item {
            color: #b91c1c;
        }

        .user-dropdown-item.logout-item:hover {
            background: #fef2f2;
            color: #991b1b;
            transform: translateX(3px);
        }

        .user-dropdown-item.logout-item .menu-icon {
            display: inline-block;
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1);
        }

        .user-dropdown-item.logout-item:hover .menu-icon {
            transform: translateX(3px);
        }

        .nav-link-login {
            color: #ffffff;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.85rem;
            padding: 0.42rem 0.85rem;
            background: rgba(255, 255, 255, 0.16);
            border: 1px solid rgba(255, 255, 255, 0.34);
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            white-space: nowrap;
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease, border-color 0.2s ease, box-shadow 0.22s ease;
        }

        .nav-link-login:hover {
            background: rgba(255, 255, 255, 0.25);
            border-color: var(--olfu-gold);
            transform: translateY(-1.5px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.16);
        }

        .nav-link-login:active {
            transform: scale(0.96);
        }

        @media screen and (min-width: 992px) {
            .navbar { padding: 1.1rem 0; }
            .logo-circle { width: 56px; height: 56px; border-width: 2.5px; }
            .brand-logo { width: 44px; height: 44px; }
            .burger-btn { padding: 8px 10px; }
        }

        /* Burger button and slide-out sidebar drawer */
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
            width: 19px;
            height: 2px;
            background-color: #ffffff;
            border-radius: 2px;
        }

        .sidebar-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            z-index: 2000;
            display: none;
            cursor: pointer;
        }

        .sidebar-overlay.active { display: block; }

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

        .sidebar-drawer.active { right: 0; }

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

        .sidebar-links a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.8rem 0.95rem;
            text-decoration: none;
            color: var(--text-primary);
            font-weight: 600;
            font-size: 0.92rem;
            border-radius: 8px;
            transition: all 0.2s ease;
        }

        .sidebar-links a:hover {
            background: var(--olfu-light);
            color: var(--olfu-green);
            transform: translateX(4px);
        }

        .sidebar-admin-link {
            background: rgba(0, 90, 54, 0.08) !important;
            border: 1px solid rgba(0, 90, 54, 0.2) !important;
            color: var(--olfu-green) !important;
            font-weight: 700 !important;
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease, color 0.2s ease, box-shadow 0.22s ease !important;
        }

        .sidebar-admin-link:hover {
            background: var(--olfu-green) !important;
            color: #ffffff !important;
            transform: translateX(4px) !important;
            box-shadow: 0 4px 12px rgba(0, 90, 54, 0.18) !important;
        }

        /* Hero banner and floating plus button */
        .hero-section {
            background: linear-gradient(135deg, rgba(1, 78, 24, 0.88) 0%, rgba(0, 90, 54, 0.9) 100%),
                        url('frontend/assets/images/OLFU Front.png') center / cover no-repeat;
            color: #ffffff;
            padding: 8.6rem 1rem 4.8rem;
            text-align: center;
            border-bottom: 3px solid var(--olfu-gold);
            width: 100%;
            position: relative;
            overflow: hidden;
        }

        .hero-content {
            max-width: 720px;
            margin: auto;
        }

        .hero-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 800;
            letter-spacing: 0.8px;
            margin-bottom: 0.75rem;
        }

        .hero-title {
            font-size: 1.9rem;
            font-weight: 800;
            margin-bottom: 0.6rem;
            letter-spacing: -0.4px;
            line-height: 1.22;
            word-wrap: break-word;
            text-shadow: 0 2px 10px rgba(0,0,0,0.32);
        }

        .hero-subtitle {
            font-size: 0.92rem;
            opacity: 0.96;
            margin-bottom: 1.4rem;
            line-height: 1.5;
            max-width: 580px;
            margin-left: auto;
            margin-right: auto;
            padding: 0 0.25rem;
            text-shadow: 0 1px 4px rgba(0,0,0,0.32);
        }

        .hero-actions {
            display: flex;
            justify-content: center;
            gap: 0.75rem;
            flex-wrap: wrap;
        }

        .btn-hero-secondary {
            background: rgba(255, 255, 255, 0.16);
            color: #ffffff;
            border: 1.5px solid rgba(255, 255, 255, 0.45);
            padding: 0.72rem 1.45rem;
            border-radius: 10px;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.88rem;
            backdrop-filter: blur(4px);
            display: inline-block;
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease;
        }

        .btn-hero-secondary:hover {
            background: rgba(255, 255, 255, 0.24);
            transform: translateY(-1.5px);
        }

        .btn-hero-secondary:active {
            transform: scale(0.97);
        }

        .floating-report-btn {
            position: fixed;
            right: 22px;
            bottom: calc(24px + env(safe-area-inset-bottom));
            width: 56px;
            height: 56px;
            border-radius: 50%;
            background: var(--olfu-green);
            color: #ffffff;
            border: 2.5px solid var(--olfu-gold);
            box-shadow: 0 10px 24px rgba(0, 90, 54, 0.32);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
            font-size: 1.5rem;
            font-weight: 800;
            line-height: 1;
            z-index: 1200;
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease, box-shadow 0.22s ease;
        }

        .floating-report-btn:hover {
            background: var(--olfu-hover);
            transform: translateY(-3px) scale(1.04);
            box-shadow: 0 14px 28px rgba(0, 90, 54, 0.38);
        }

        .floating-report-btn:active {
            transform: scale(0.95);
        }

        /* Step cards, search/filter bar, and item feed grid */
        .process-cards-section {
            max-width: 1140px;
            margin: -1.6rem auto 1.75rem;
            padding: 0 1rem;
            position: relative;
            z-index: 10;
        }

        .process-cards-wrapper {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 0.9rem;
            width: 100%;
        }

        .step-card {
            padding: 1.15rem 1.2rem;
            border-radius: 14px;
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
        }

        .step-card-icon {
            font-size: 1.4rem;
            line-height: 1;
            flex-shrink: 0;
        }

        .step-card-body h3 {
            font-size: 0.94rem;
            color: var(--text-primary);
            margin-bottom: 0.22rem;
            font-weight: 700;
        }

        .step-card-body p {
            font-size: 0.8rem;
            color: var(--text-secondary);
            line-height: 1.42;
        }

        .container {
            max-width: 1140px;
            margin: 1rem auto 1.5rem;
            padding: 0 1rem;
        }

        .filter-card {
            padding: 1.25rem 1.35rem;
            border-radius: 14px;
            border-left: 4px solid var(--olfu-green) !important;
            margin-bottom: 1.25rem;
        }

        .filter-card h2 {
            color: var(--olfu-green);
            font-size: 1.25rem;
            font-weight: 800;
        }

        .filter-card p {
            color: var(--text-secondary);
            font-size: 0.86rem;
            margin-top: 4px;
        }

        .feed-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.8rem;
            margin-top: 0.95rem;
            padding-top: 0.95rem;
            border-top: 1px solid #e2e8f0;
        }

        .search-input-wrap {
            position: relative;
            flex: 1 1 260px;
            max-width: 440px;
            width: 100%;
        }

        .search-icon {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            font-size: 0.9rem;
            pointer-events: none;
        }

        .search-input {
            width: 100%;
            padding: 0.65rem 2.2rem 0.65rem 2.35rem;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 16px; /* Prevents iOS Safari auto-zoom on focus */
            color: var(--text-primary);
            background: #ffffff;
            outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .search-input::-webkit-search-cancel-button {
            -webkit-appearance: none;
            appearance: none;
        }

        .search-input:focus {
            border-color: var(--olfu-green);
            box-shadow: 0 0 0 3px rgba(0, 90, 54, 0.1);
        }

        .clear-search-btn {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--text-secondary);
            font-size: 1.1rem;
            cursor: pointer;
            display: none;
            line-height: 1;
            padding: 4px 6px;
        }

        .clear-search-btn.visible {
            display: inline-block;
        }

        .status-filter-group {
            display: flex;
            flex-wrap: nowrap;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            gap: 0.45rem;
            padding-bottom: 2px;
            scrollbar-width: none;
        }

        .status-filter-group::-webkit-scrollbar {
            display: none;
        }

        .filter-pill {
            padding: 0.5rem 0.95rem;
            border-radius: 20px;
            border: 1.5px solid #cbd5e1;
            background: #ffffff;
            color: var(--text-primary);
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
            flex-shrink: 0;
            transition: all 0.2s ease;
        }

        .filter-pill:hover {
            border-color: var(--olfu-green);
            color: var(--olfu-green);
        }

        .filter-pill.active {
            background: var(--olfu-green);
            border-color: var(--olfu-green);
            color: #ffffff;
        }

        .items-grid {
            display: grid !important;
            grid-template-columns: repeat(3, 1fr) !important;
            gap: 1.15rem !important;
        }

        .item-card {
            border-radius: 14px;
            overflow: hidden;
            position: relative;
            display: flex;
            flex-direction: column;
            transition: transform 0.22s ease, box-shadow 0.22s ease;
        }

        .item-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 26px rgba(0, 90, 54, 0.1) !important;
        }

        .badge {
            position: absolute;
            top: 12px;
            left: 12px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 800;
            letter-spacing: 0.8px;
            z-index: 2;
        }

        .badge-lost {
            background: #fee2e2;
            color: var(--lost-color);
            border: 1px solid #fecaca;
        }

        .badge-found {
            background: #dcfce7;
            color: var(--found-color);
            border: 1px solid #bbf7d0;
        }

        .badge-claimed {
            background: #f1f5f9;
            color: #334155;
            border: 1px solid #cbd5e1;
        }

        .card-img-wrapper {
            width: 100%;
            height: 200px;
            background: #f8fafc;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0.85rem;
            border-bottom: 1px solid #e2e8f0;
            cursor: zoom-in;
            position: relative;
        }

        .card-img-wrapper img {
            max-width: 100%;
            max-height: 100%;
            width: auto;
            height: auto;
            object-fit: contain;
            display: block;
            margin: auto;
            transition: transform 0.25s ease;
        }

        .card-img-wrapper:hover img {
            transform: scale(1.04);
        }

        .card-content {
            padding: 1.1rem;
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
            flex-grow: 1;
        }

        .card-content h3 {
            font-size: 1.04rem;
            color: var(--text-primary);
            font-weight: 700;
            margin: 0;
            text-transform: capitalize;
        }

        .submitted-timestamp {
            font-size: 0.75rem;
            color: var(--text-secondary);
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .location-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--olfu-green);
            background-color: var(--olfu-light);
            padding: 4px 10px;
            border-radius: 20px;
            width: fit-content;
            max-width: 100%;
            margin: 2px 0 8px 0;
        }

        .btn-claim {
            margin-top: auto;
            padding: 0.75rem;
            background: var(--olfu-green);
            color: #ffffff;
            border: none;
            border-radius: 9px;
            font-weight: 700;
            font-size: 0.88rem;
            cursor: pointer;
            transition: background 0.2s ease, transform 0.18s cubic-bezier(0.22, 1, 0.36, 1);
            width: 100%;
        }

        .btn-claim:hover {
            background: var(--olfu-hover);
            transform: translateY(-1px);
        }

        .btn-claim:active {
            transform: scale(0.98);
        }

        .btn-claim.claimed-btn {
            background: #475569;
        }

        .btn-claim.claimed-btn:hover {
            background: #334155;
        }

        .owner-post-tag {
            margin-top: auto;
            padding: 0.65rem;
            background: #f1f5f9;
            color: #475569;
            border: 1px dashed #cbd5e1;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.8rem;
            text-align: center;
            width: 100%;
        }

        .no-match-box {
            grid-column: 1 / -1;
            text-align: center;
            padding: 2.5rem 1.25rem;
            border-radius: 14px;
            border: 2px dashed #cbd5e1;
            display: none;
        }

        /* Guest login gate styles */
        .auth-gate-box {
            text-align: center;
            padding: 2rem 1.15rem;
            border-radius: 16px;
            border: 2px dashed rgba(0, 90, 54, 0.35);
            max-width: 640px;
            margin: 1rem auto;
        }

        .auth-gate-title {
            color: var(--olfu-green);
            font-size: 1.22rem;
            font-weight: 800;
            margin-bottom: 0.45rem;
        }

        .auth-gate-text {
            color: var(--text-secondary);
            font-size: 0.86rem;
            line-height: 1.5;
            margin-bottom: 1.35rem;
        }

        .auth-gate-actions {
            display: flex;
            justify-content: center;
            gap: 0.75rem;
            flex-wrap: wrap;
        }

        .btn-auth-login {
            background: var(--olfu-green);
            color: white;
            padding: 0.78rem 1.45rem;
            border-radius: 10px;
            font-weight: 700;
            text-decoration: none;
            font-size: 0.88rem;
            display: inline-block;
            box-shadow: 0 4px 12px rgba(0, 90, 54, 0.2);
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease, box-shadow 0.22s ease;
        }

        .btn-auth-login:hover {
            background: var(--olfu-hover);
            transform: translateY(-2px);
            box-shadow: 0 7px 16px rgba(0, 90, 54, 0.28);
        }

        .btn-auth-login:active {
            transform: scale(0.97);
        }

        .btn-auth-register {
            background: #ffffff;
            color: var(--olfu-green);
            border: 2px solid var(--olfu-green);
            padding: 0.78rem 1.45rem;
            border-radius: 10px;
            font-weight: 700;
            text-decoration: none;
            font-size: 0.88rem;
            display: inline-block;
            transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease, box-shadow 0.22s ease;
        }

        .btn-auth-register:hover {
            background: var(--olfu-light);
            transform: translateY(-2px);
            box-shadow: 0 5px 14px rgba(0, 90, 54, 0.14);
        }

        .btn-auth-register:active {
            transform: scale(0.97);
        }

        /* Footer styles */
        .footer {
            background: #003906;
            color: #cbd5e1;
            padding: 2.5rem 1rem calc(1.5rem + env(safe-area-inset-bottom));
            margin-top: 3rem;
            border-top: 4px solid var(--olfu-gold);
            width: 100%;
        }

        .footer-container {
            max-width: 1140px;
            margin: auto;
            display: grid;
            grid-template-columns: 1.5fr 1fr 1.2fr;
            gap: 2rem;
            text-align: left;
        }

        .footer-brand {
            display: flex;
            flex-direction: column;
            gap: 0.8rem;
        }

        .footer-brand-header {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .footer-logo {
            width: 38px;
            height: 38px;
            background: #ffffff;
            border-radius: 50%;
            padding: 2px;
            border: 1.5px solid var(--olfu-gold);
            object-fit: contain;
        }

        .footer-brand h4 {
            color: #ffffff;
            font-size: 1.05rem;
            font-weight: 800;
            line-height: 1.2;
        }

        .footer-brand p {
            font-size: 0.82rem;
            color: #94a3b8;
            line-height: 1.5;
        }

        .footer-title {
            color: var(--olfu-gold);
            font-size: 0.88rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            margin-bottom: 0.9rem;
        }

        .footer-links {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: 0.65rem;
        }

        .footer-links a {
            color: #cbd5e1;
            text-decoration: none;
            font-size: 0.86rem;
            font-weight: 500;
            transition: color 0.2s ease;
        }

        .footer-links a:hover {
            color: var(--olfu-gold);
            text-decoration: underline;
        }

        .footer-info-box {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.1);
            padding: 0.85rem 1rem;
            border-radius: 10px;
            font-size: 0.8rem;
            line-height: 1.5;
            color: #e2e8f0;
        }

        .footer-bottom {
            max-width: 1140px;
            margin: 1.75rem auto 0;
            padding-top: 1.1rem;
            border-top: 1px solid rgba(255, 255, 255, 0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.6rem;
            font-size: 0.76rem;
            color: #64748b;
        }

        /* Modals, activity tabs, cancel/remove buttons, lightbox, and campus map styles */
        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.62);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            align-items: center;
            justify-content: center;
            z-index: 3000;
            padding: 1rem;
            cursor: pointer;
        }

        .modal-content {
            padding: 1.5rem 1.25rem;
            border-radius: 16px;
            width: 100%;
            max-width: 720px;
            position: relative;
            background: #ffffff;
            box-shadow: 0 20px 45px rgba(0, 0, 0, 0.25);
            max-height: 88dvh;
            overflow-y: auto;
            cursor: default;
        }

        .activity-tabs {
            display: flex;
            gap: 0.5rem;
            margin: 0.9rem 0 1.1rem;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 0.65rem;
        }

        .activity-tab-btn {
            flex: 1;
            padding: 0.52rem 0.75rem;
            border-radius: 8px;
            border: 1.5px solid #cbd5e1;
            background: #ffffff;
            color: var(--text-primary);
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s ease;
        }

        .activity-tab-btn.active {
            background: var(--olfu-green);
            border-color: var(--olfu-green);
            color: #ffffff;
        }

        .activity-list {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
        }

        .activity-entry {
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            border-radius: 12px;
            padding: 0.9rem 1rem;
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
        }

        .activity-entry.clickable {
            cursor: pointer;
            transition: border-color 0.16s ease, box-shadow 0.16s ease, background-color 0.16s ease;
        }

        .activity-entry.clickable:hover {
            border-color: var(--olfu-green);
            background: #ffffff;
            box-shadow: 0 4px 12px rgba(0, 90, 54, 0.06);
        }

        .activity-entry.clickable:focus-visible {
            outline: 2px solid var(--olfu-green);
            outline-offset: 2px;
        }

        .activity-entry-action {
            font-size: 0.76rem;
            font-weight: 700;
            color: var(--olfu-green);
            margin-top: 2px;
        }

        .btn-cancel-claim,
        .btn-remove-report {
            align-self: flex-start;
            margin-top: 4px;
            padding: 0.42rem 0.82rem;
            border-radius: 7px;
            border: 1px solid #fecaca;
            background: #fef2f2;
            color: #b91c1c;
            font-size: 0.76rem;
            font-weight: 700;
            cursor: pointer;
            transition: background-color 0.16s ease, color 0.16s ease;
        }

        .btn-cancel-claim:hover,
        .btn-remove-report:hover {
            background: #dc2626;
            color: #ffffff;
        }

        .activity-entry-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            flex-wrap: wrap;
        }

        .activity-pill {
            font-size: 0.7rem;
            font-weight: 800;
            padding: 3px 9px;
            border-radius: 20px;
            background: #e2e8f0;
            color: #334155;
        }

        .activity-pill.approved,
        .activity-pill.claimed,
        .activity-pill.found {
            background: #dcfce7;
            color: #15803d;
        }

        .activity-pill.pending,
        .activity-pill.pending.approval,
        .activity-pill.in.custody {
            background: #fef9c3;
            color: #854d0e;
        }

        .activity-pill.rejected,
        .activity-pill.lost {
            background: #fee2e2;
            color: #b91c1c;
        }

        .activity-pill.cancelled {
            background: #f1f5f9;
            color: #475569;
        }

        .lightbox-card {
            max-width: 680px;
            padding: 1.35rem;
        }

        .lightbox-img-box {
            width: 100%;
            max-height: 56vh;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0.85rem;
            overflow: hidden;
            margin: 0.8rem 0 0.95rem;
        }

        .lightbox-img-box img {
            max-width: 100%;
            max-height: 52vh;
            width: auto;
            height: auto;
            object-fit: contain;
            border-radius: 8px;
        }

        .lightbox-meta {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.65rem;
            margin-bottom: 0.95rem;
        }

        .close-btn {
            display: none !important;
        }

        .campus-map-wrapper {
            width: 100%;
            border-radius: 10px;
            overflow: hidden;
            margin-bottom: 0.8rem;
            border: 1.5px solid #cbd5e1;
            background: #ffffff;
            box-shadow: 0 4px 12px rgba(0,0,0,0.05);
            position: relative;
            cursor: zoom-in;
            height: 340px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .campus-map-img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
            display: block;
            transition: transform 0.2s ease-out;
            transform-origin: center center;
            user-select: none;
            pointer-events: auto;
        }

        .campus-map-wrapper.zoomed { cursor: grab; }
        .campus-map-wrapper.zoomed:active { cursor: grabbing; }

        .zoom-instruction {
            font-size: 0.75rem;
            color: #64748b;
            text-align: center;
            margin-bottom: 0.8rem;
            font-weight: 600;
        }

        /* Responsive breakpoints (Tablet & iPhone / Mobile) */
        @media screen and (max-width: 850px) {
            .items-grid { grid-template-columns: repeat(2, 1fr) !important; }
        }

        @media screen and (max-width: 768px) {
            .footer-container { grid-template-columns: 1fr; gap: 1.65rem; }
            .footer-bottom { flex-direction: column; text-align: center; }
        }

        @media screen and (max-width: 650px) {
            .navbar {
                padding: calc(0.62rem + env(safe-area-inset-top)) 0 0.62rem;
            }
            .nav-container {
                padding: 0 0.85rem;
                gap: 0.45rem;
            }
            .brand-link {
                gap: 8px;
            }
            .brand-campus,
            .brand-divider {
                display: none;
            }
            .logo-circle {
                width: 38px;
                height: 38px;
                border-width: 1.5px;
            }
            .brand-logo {
                width: 30px;
                height: 30px;
            }
            .brand-stacked {
                gap: 2px;
            }
            .brand-line-top {
                font-size: 0.74rem;
                letter-spacing: 0.5px;
            }
            .brand-line-bottom {
                font-size: 0.78rem;
                letter-spacing: 1.5px;
            }
            .nav-link-login {
                font-size: 0.78rem;
                padding: 0.36rem 0.68rem;
                border-radius: 7px;
            }
            .user-greeting-chip {
                padding: 3px 9px 3px 4px;
                gap: 5px;
            }
            .user-avatar-circle {
                width: 22px;
                height: 22px;
                font-size: 0.65rem;
            }
            .user-name-title {
                font-size: 0.76rem;
                max-width: 82px;
                overflow: hidden;
                text-overflow: ellipsis;
            }
            .burger-btn {
                padding: 6px 8px;
                gap: 3.5px;
            }
            .burger-bar {
                width: 17px;
            }

            /* Hero & floating action button on iPhone 16 */
            .hero-section {
                padding: calc(5.2rem + env(safe-area-inset-top)) 1rem 2.8rem;
            }
            .hero-badge {
                font-size: 0.65rem;
                padding: 4px 10px;
                margin-bottom: 0.6rem;
            }
            .hero-title {
                font-size: 1.38rem;
                line-height: 1.25;
                margin-bottom: 0.5rem;
            }
            .hero-subtitle {
                font-size: 0.83rem;
                line-height: 1.45;
                margin-bottom: 1.15rem;
            }
            .hero-actions {
                flex-direction: column;
                width: 100%;
            }
            .btn-hero-secondary {
                width: 100%;
                text-align: center;
                padding: 0.72rem 1rem;
                font-size: 0.85rem;
            }

            /* Compact horizontal step cards on mobile */
            .process-cards-section {
                margin: -1.15rem auto 1.25rem;
                padding: 0 0.85rem;
            }
            .process-cards-wrapper {
                grid-template-columns: 1fr;
                gap: 0.65rem;
            }
            .step-card {
                flex-direction: row;
                align-items: flex-start;
                gap: 0.75rem;
                padding: 0.88rem 0.95rem;
                border-radius: 12px;
            }
            .step-card-icon {
                font-size: 1.3rem;
                margin-top: 1px;
            }
            .step-card-body h3 {
                font-size: 0.88rem;
                margin-bottom: 0.15rem;
            }
            .step-card-body p {
                font-size: 0.77rem;
                line-height: 1.38;
            }

            /* Container, filter card & single-column feed cards */
            .container {
                padding: 0 0.85rem;
                margin: 0.75rem auto 1.25rem;
            }
            .filter-card {
                padding: 1rem;
                border-radius: 12px;
                margin-bottom: 1rem;
            }
            .filter-card h2 {
                font-size: 1.1rem;
            }
            .filter-card p {
                font-size: 0.8rem;
            }
            .items-grid {
                grid-template-columns: 1fr !important;
                gap: 0.95rem !important;
            }
            .card-img-wrapper {
                height: 185px;
            }
            .auth-gate-box {
                padding: 1.65rem 1rem;
            }
            .auth-gate-actions {
                flex-direction: column;
            }
            .btn-auth-login,
            .btn-auth-register {
                width: 100%;
                text-align: center;
            }
            .floating-report-btn {
                width: 52px;
                height: 52px;
                right: 16px;
                bottom: calc(18px + env(safe-area-inset-bottom));
                font-size: 1.35rem;
            }
            .campus-map-wrapper {
                height: 250px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation: none !important;
                transition: none !important;
            }
        }
    </style>
</head>
<body>

    <!-- Navbar with OLFU website link and account controls -->
    <header class="navbar">
        <div class="nav-container">
            <a href="https://fatima.edu.ph/" target="_blank" rel="noopener noreferrer" class="brand-link" title="Visit Official OLFU Website">
                <div class="logo-circle">
                    <img src="frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal" class="brand-logo">
                </div>
                <div class="brand-text-group">
                    <div class="brand-stacked">
                        <span class="brand-line-top">OUR LADY OF FATIMA</span>
                        <span class="brand-line-bottom">U N I V E R S I T Y</span>
                    </div>
                    <span class="brand-divider">|</span>
                    <span class="brand-campus">ANTIPOLO CAMPUS</span>
                </div>
            </a>

            <div class="nav-right">
                <?php if ($is_logged_in): ?>
                    <div class="user-menu-wrapper" id="userMenuWrapper">
                        <button
                            type="button"
                            class="user-greeting-chip"
                            id="userGreetingBtn"
                            aria-expanded="false"
                            aria-haspopup="menu">
                            <div class="user-avatar-circle">
                                <?php echo htmlspecialchars($user_initials); ?>
                            </div>
                            <span class="user-name-title">Hi, <?php echo htmlspecialchars($first_name); ?> 👋🏻</span>
                            <span class="user-chevron">▾</span>
                        </button>

                        <div class="user-dropdown-menu" id="userDropdownMenu" role="menu">
                            <button type="button" class="user-dropdown-item" role="menuitem" onclick="openMyActivityModal('reports'); closeUserDropdown();">
                                <span class="menu-icon">📋</span>
                                <span>My Reports &amp; Claims</span>
                            </button>
                            <a href="backend/login/forgot_password.php" class="user-dropdown-item" role="menuitem">
                                <span class="menu-icon">🔑</span>
                                <span>Change Password</span>
                            </a>
                            <div class="user-dropdown-divider"></div>
                            <a href="backend/login/logout.php" class="user-dropdown-item logout-item" role="menuitem">
                                <span class="menu-icon">🚪</span>
                                <span>Log Out Account</span>
                            </a>
                        </div>
                    </div>
                <?php else: ?>
                    <a href="backend/login/login.php" class="nav-link-login">Login</a>
                <?php endif; ?>

                <button class="burger-btn" onclick="openSidebar()" aria-label="Open Navigation Settings">
                    <span class="burger-bar"></span>
                    <span class="burger-bar"></span>
                    <span class="burger-bar"></span>
                </button>
            </div>
        </div>
    </header>

    <!-- Slide-out navigation drawer -->
    <div id="sidebarOverlay" class="sidebar-overlay" onclick="closeSidebar()"></div>
    <aside id="sidebarDrawer" class="sidebar-drawer">
        <div class="sidebar-header">
            <h3>MENU</h3>
            <span class="sidebar-close" onclick="closeSidebar()">&times;</span>
        </div>
        
        <nav class="sidebar-links">
            <div class="sidebar-section-title">Support & Help Desk</div>
            <a href="javascript:void(0)" onclick="openContactModal(); closeSidebar();">📞 Contact Support</a>
            <a href="javascript:void(0)" onclick="openGuidelinesModal(); closeSidebar();">📋 Claiming Guidelines</a>
            <a href="javascript:void(0)" onclick="openBuildingsModal(); closeSidebar();">🏢 Campus Map & Buildings</a>

            <hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 0.6rem 0;">
            <div class="sidebar-section-title">Account & Administration</div>
            <a href="backend/admin/dashboard.php" class="sidebar-admin-link">🛡️ Custodian Login</a>
        </nav>

        <div style="margin-top: auto; padding-top: 1rem; border-top: 1px solid #e2e8f0; font-size: 0.8rem; color: #94a3b8; text-align: center;">
            Our Lady of Fatima University Antipolo
        </div>
    </aside>

    <!-- Hero section -->
    <section class="hero-section">
        <div class="hero-content">
            <span class="hero-badge glass-badge">OFFICIAL CAMPUS RECOVERY DESK</span>
            <h1 class="hero-title">Lost or Found Something at OLFU Antipolo?</h1>
            <p class="hero-subtitle">Report misplaced items or claim belongings recovered across campus facilities.</p>
            <div class="hero-actions">
                <a href="#itemsContainer" class="btn-hero-secondary">Browse Belongings Feed</a>
            </div>
        </div>
    </section>

    <!-- Three-step claiming guide cards -->
    <section class="process-cards-section">
        <div class="process-cards-wrapper">
            <div class="glass-panel step-card">
                <div class="step-card-icon">🔎</div>
                <div class="step-card-body">
                    <h3>1. Search the Feed</h3>
                    <p>Check updates with facility location tags across campus grounds.</p>
                </div>
            </div>
            <div class="glass-panel step-card">
                <div class="step-card-icon">📝</div>
                <div class="step-card-body">
                    <h3>2. Submit Claim Proof</h3>
                    <p>Use the Claim button to submit identifying proof using your OLFU email.</p>
                </div>
            </div>
            <div class="glass-panel step-card">
                <div class="step-card-icon">🏛️</div>
                <div class="step-card-body">
                    <h3>3. Claim at Guard House</h3>
                    <p>Present your valid OLFU Student ID at the Campus Security Desk for handover.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Main belongings feed and search/filter controls -->
    <main class="container" id="itemsContainer">
        <section class="glass-panel filter-card">
            <h2>Campus Belongings Feed</h2>
            <p>Real-time lost and found updates across OLFU Antipolo.</p>

            <?php if ($is_logged_in): ?>
                <div class="feed-controls">
                    <div class="search-input-wrap">
                        <span class="search-icon">🔍</span>
                        <input
                            type="search"
                            id="feedSearchInput"
                            class="search-input"
                            placeholder="Search item name or building (e.g. Phone, JSB)..."
                            aria-label="Search lost, found, or claimed items">
                        <button
                            type="button"
                            id="clearSearchBtn"
                            class="clear-search-btn"
                            title="Clear search"
                            aria-label="Clear search">&times;</button>
                    </div>

                    <div class="status-filter-group" role="group" aria-label="Filter items by status">
                        <button type="button" class="filter-pill active" data-status="ALL">All</button>
                        <button type="button" class="filter-pill" data-status="LOST">Lost</button>
                        <button type="button" class="filter-pill" data-status="FOUND">Found</button>
                        <button type="button" class="filter-pill" data-status="CLAIMED">Claimed</button>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($is_logged_in): ?>
            <section class="items-grid" id="itemsGrid">
                <?php
                // Approved items feed rendering
                $upload_dir = 'uploads/';
                $images = glob($upload_dir . '*.{jpg,jpeg,png,webp}', GLOB_BRACE);
                $approved_images = [];

                if (!empty($images)) {
                    rsort($images);
                    foreach ($images as $img_path) {
                        $fn = basename($img_path);
                        $meta = is_array($items_data[$fn] ?? null) ? $items_data[$fn] : [];
                        $approval_state = strtolower((string) ($meta['approval_status'] ?? 'approved'));
                        $is_archived = ($approval_state === 'archived') || !empty($meta['is_archived']);
                        if ($approval_state === 'approved' && !$is_archived) {
                            $approved_images[] = $img_path;
                        }
                    }
                }

                if (!empty($approved_images)):
                    $sample_buildings = [
                        'Vicente M. Santos Bldg (VMS)',
                        'Juliet Santos Bldg (JSB)',
                        'St. John the Baptist Hall (SJBH)',
                        'St. Catherine Hall (SCH)',
                        'San Pedro Calungsod Bldg (SPCB)',
                        'Athletics & Gym Center',
                    ];

                    foreach ($approved_images as $img_path):
                        $filename     = basename($img_path);
                        $display_name = $items_data[$filename]['item_name'] ?? ucwords(str_replace('_', ' ', preg_replace('/^\d+_/', '', pathinfo($filename, PATHINFO_FILENAME))));
                        $display_name = (string) $display_name;

                        $assigned_location = $items_data[$filename]['location'] ?? $sample_buildings[crc32($filename) % count($sample_buildings)];
                        $custody_status    = $status_data[$filename] ?? ($items_data[$filename]['status'] ?? 'IN CUSTODY');
                        $report_type       = strtoupper((string) ($items_data[$filename]['report_type'] ?? 'LOST'));
                        $is_claimed        = ($custody_status === 'CLAIMED');
                        $is_own_report     = in_array($filename, $owned_filenames, true);
                        $is_own_post       = $is_own_report && !$is_claimed;
                        $own_post_label    = ($report_type === 'FOUND') ? 'Reported by You (Found)' : 'Reported by You (Lost)';
                        $owned_report_filename = $is_own_report ? $filename : '';

                        $norm_name = strtolower(trim($display_name));
                        $has_user_claimed = isset($user_claimed_items[$norm_name]);
                        $pending_claim_id = $pending_claim_ids[$norm_name] ?? 0;

                        $raw_submitted = $items_data[$filename]['submitted_at']
                            ?? $items_data[$filename]['date_submitted']
                            ?? $items_data[$filename]['created_at']
                            ?? null;

                        if (!empty($raw_submitted) && strtotime((string) $raw_submitted) !== false) {
                            $submitted_label = date('M j, Y • g:i A', strtotime((string) $raw_submitted));
                        } elseif (file_exists($img_path) && filemtime($img_path) !== false) {
                            $submitted_label = date('M j, Y • g:i A', filemtime($img_path));
                        } else {
                            $submitted_label = 'Submitted on record';
                        }

                        if ($is_claimed) {
                            $badge_text  = 'CLAIMED';
                            $badge_class = 'badge-claimed';
                        } elseif ($report_type === 'FOUND') {
                            $badge_text  = 'FOUND';
                            $badge_class = 'badge-found';
                        } else {
                            $badge_text  = 'LOST';
                            $badge_class = 'badge-lost';
                        }

                        $claim_url = 'backend/claim_item.php?item=' . urlencode($display_name);
                ?>
                    <article
                        class="glass-panel item-card"
                        data-title="<?php echo htmlspecialchars(strtolower($display_name), ENT_QUOTES, 'UTF-8'); ?>"
                        data-location="<?php echo htmlspecialchars(strtolower($assigned_location), ENT_QUOTES, 'UTF-8'); ?>"
                        data-status="<?php echo htmlspecialchars($badge_text, ENT_QUOTES, 'UTF-8'); ?>"
                        data-pending-claim-id="<?php echo (int) $pending_claim_id; ?>"
                        data-report-filename="<?php echo htmlspecialchars($owned_report_filename, ENT_QUOTES, 'UTF-8'); ?>">
                        <span class="badge <?php echo $badge_class; ?>">
                            <?php echo $badge_text; ?>
                        </span>
                        <div
                            class="card-img-wrapper"
                            title="Click to view larger image"
                            onclick="openImageLightbox(<?php echo htmlspecialchars(json_encode($img_path), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($display_name), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($badge_text), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($assigned_location), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($submitted_label), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($claim_url), ENT_QUOTES, 'UTF-8'); ?>, <?php echo $is_claimed ? 'true' : 'false'; ?>, <?php echo $is_own_post ? 'true' : 'false'; ?>, <?php echo $has_user_claimed ? 'true' : 'false'; ?>, <?php echo htmlspecialchars(json_encode($own_post_label), ENT_QUOTES, 'UTF-8'); ?>, true, <?php echo (int) $pending_claim_id; ?>, <?php echo htmlspecialchars(json_encode($owned_report_filename), ENT_QUOTES, 'UTF-8'); ?>)">
                            <img src="<?php echo htmlspecialchars($img_path); ?>" alt="<?php echo htmlspecialchars($display_name); ?>">
                        </div>
                        <div class="card-content">
                            <h3><?php echo htmlspecialchars($display_name); ?></h3>
                            <span class="submitted-timestamp">🕒 <?php echo htmlspecialchars($submitted_label); ?></span>
                            <div class="location-badge">
                                <span class="pin-icon">📍</span>
                                <span class="building-name"><?php echo htmlspecialchars($assigned_location); ?></span>
                            </div>
                            <?php if ($is_own_post): ?>
                                <div class="owner-post-tag"><?php echo htmlspecialchars($own_post_label); ?></div>
                            <?php elseif ($has_user_claimed && !$is_claimed): ?>
                                <div class="owner-post-tag">Claim Requested (Pending)</div>
                            <?php else: ?>
                                <button
                                    class="btn-claim <?php echo $is_claimed ? 'claimed-btn' : ''; ?>"
                                    onclick="window.location.href='<?php echo htmlspecialchars($claim_url, ENT_QUOTES, 'UTF-8'); ?>'">
                                    <?php echo $is_claimed ? 'Claimed (View Details)' : 'Claim Item'; ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php 
                    endforeach;
                ?>
                    <div class="glass-panel no-match-box" id="noMatchBox">
                        <p style="color: #64748b; font-size: 0.95rem; margin-bottom: 0.5rem;">No items match your current search or status filter.</p>
                        <button type="button" id="resetFiltersBtn" style="background: none; border: none; color: var(--olfu-green); font-weight: 700; cursor: pointer; text-decoration: underline;">Reset search &amp; filters</button>
                    </div>
                <?php
                else: 
                ?>
                    <div class="glass-panel" style="grid-column: 1 / -1; text-align: center; padding: 3.25rem 1.25rem; border-radius: 14px; border: 2px dashed #cbd5e1;">
                        <p style="color: #64748b; font-size: 1rem; margin-bottom: 0.5rem;">No approved lost or found items on the live feed right now.</p>
                        <a href="report.php" style="color: var(--olfu-green); font-weight: 700; text-decoration: none;">Report an item now &rarr;</a>
                    </div>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <!-- Login prompt when signed out -->
            <section class="glass-panel auth-gate-box">
                <div style="font-size: 2.35rem; margin-bottom: 0.55rem;">🔒</div>
                <h3 class="auth-gate-title">OLFU Account Required</h3>
                <p class="auth-gate-text">To view detailed photos of lost items, inspect campus locations, and file recovery claims, please sign in using your official Our Lady of Fatima University account.</p>
                <div class="auth-gate-actions">
                    <a href="backend/login/login.php" class="btn-auth-login">Sign In with OLFU Account</a>
                    <a href="backend/login/signup.php" class="btn-auth-register">Register Account</a>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <!-- Floating plus button to report an item -->
    <?php if ($is_logged_in): ?>
        <a
            href="report.php"
            class="floating-report-btn"
            title="Report Item"
            aria-label="Report Item">+</a>
    <?php endif; ?>

    <!-- Footer with navigation and campus desk hours -->
    <footer class="footer">
        <div class="footer-container">
            <div class="footer-brand">
                <div class="footer-brand-header">
                    <img src="frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal" class="footer-logo">
                    <div>
                        <h4>OLFU Antipolo</h4>
                        <span style="font-size: 0.75rem; color: var(--olfu-gold); font-weight: 700;">Lost & Found Portal</span>
                    </div>
                </div>
                <p>The official campus recovery platform designed to log, track, and return misplaced belongings to students and faculty across OLFU Antipolo facilities.</p>
            </div>

            <div>
                <h5 class="footer-title">Portal Navigation</h5>
                <ul class="footer-links">
                    <li><a href="javascript:void(0)" onclick="openContactModal()">📞 Campus Help Desk</a></li>
                    <li><a href="javascript:void(0)" onclick="openGuidelinesModal()">📋 Claiming Guidelines</a></li>
                    <li><a href="javascript:void(0)" onclick="openBuildingsModal()">🗺️ Campus Map & Directory</a></li>
                    <li><a href="backend/admin/dashboard.php">🛡️ Custodian Admin Portal</a></li>
                </ul>
            </div>

            <div>
                <h5 class="footer-title">Turnover & Claiming Desk</h5>
                <div class="footer-info-box">
                    <strong style="color: #ffffff;">📍 Main Security Desk (Gate 1)</strong><br>
                    Km 26 Sumulong Hwy, Antipolo, Rizal<br><br>
                    <strong style="color: #ffffff;">⏰ Operating Hours:</strong><br>
                    Monday – Saturday: 7:00 AM – 7:00 PM
                </div>
            </div>
        </div>

        <div class="footer-bottom">
            <p>&copy; <?php echo date('Y'); ?> Our Lady of Fatima University - Antipolo Campus. All rights reserved.</p>
            <p>Designed for OLFU Student Recovery Services</p>
        </div>
    </footer>

    <!-- User reports and claims modal -->
    <div id="myActivityModal" class="modal" onclick="if(event.target === this) closeMyActivityModal();">
        <div class="glass-panel modal-content">
            <button type="button" class="close-btn" onclick="closeMyActivityModal()" aria-label="Close my activity">&times;</button>
            <h3 style="color: var(--olfu-green); font-size: 1.15rem; font-weight: 800; margin-bottom: 0.25rem;">📋 My Reports &amp; Claims</h3>
            <p style="font-size: 0.82rem; color: var(--text-secondary);">View the status of items you reported (including items waiting for approval) and recovery claims you submitted.</p>

            <?php if (isset($_GET['claim_cancel'])): ?>
                <?php $cancel_state = $_GET['claim_cancel']; ?>
                <div style="margin-top: 0.75rem; padding: 0.65rem 0.85rem; border-radius: 8px; font-size: 0.82rem; font-weight: 700; <?php echo $cancel_state === 'success' ? 'background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0;' : 'background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca;'; ?>">
                    <?php echo $cancel_state === 'success' ? 'Claim cancelled successfully.' : 'Unable to cancel claim (' . htmlspecialchars((string) $cancel_state) . ').'; ?>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['report_remove'])): ?>
                <?php $remove_state = $_GET['report_remove']; ?>
                <div style="margin-top: 0.75rem; padding: 0.65rem 0.85rem; border-radius: 8px; font-size: 0.82rem; font-weight: 700; <?php echo $remove_state === 'success' ? 'background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0;' : 'background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca;'; ?>">
                    <?php echo $remove_state === 'success' ? 'Report removed successfully.' : 'Unable to remove report (' . htmlspecialchars((string) $remove_state) . ').'; ?>
                </div>
            <?php endif; ?>

            <div class="activity-tabs" role="tablist">
                <button type="button" class="activity-tab-btn active" id="tabReportsBtn" onclick="switchActivityTab('reports')">
                    My Reports (<?php echo count($my_reports); ?>)
                </button>
                <button type="button" class="activity-tab-btn" id="tabClaimsBtn" onclick="switchActivityTab('claims')">
                    My Claims (<?php echo count($my_claims); ?>)
                </button>
            </div>

            <div class="activity-list" id="panelMyReports">
                <?php if (!empty($my_reports)): ?>
                    <?php foreach ($my_reports as $rep): ?>
                        <?php $pill_cls = strtolower(str_replace(' ', '.', $rep['status'])); ?>
                        <div
                            class="activity-entry clickable"
                            role="button"
                            tabindex="0"
                            onclick="openActivityItemPreview(<?php echo htmlspecialchars(json_encode($rep['item_name']), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($rep['claim_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($rep['location'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($rep['date_label'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($rep['status'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($rep['img_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo !empty($rep['is_approved']) ? 'true' : 'false'; ?>, 0, <?php echo htmlspecialchars(json_encode($rep['filename'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>)"
                            onkeydown="if(event.key === 'Enter' || event.key === ' ') { event.preventDefault(); this.click(); }">
                            <div class="activity-entry-top">
                                <strong style="font-size: 0.95rem; color: var(--text-primary);"><?php echo htmlspecialchars($rep['item_name']); ?></strong>
                                <span class="activity-pill <?php echo htmlspecialchars($pill_cls); ?>">
                                    <?php echo htmlspecialchars($rep['report_type'] . ' • ' . $rep['status']); ?>
                                </span>
                            </div>
                            <div style="font-size: 0.78rem; color: var(--text-secondary);">
                                📍 <?php echo htmlspecialchars($rep['location']); ?> &nbsp;•&nbsp; 🕒 <?php echo htmlspecialchars($rep['date_label']); ?>
                            </div>
                            <?php if (!empty($rep['notes'])): ?>
                                <p style="font-size: 0.8rem; color: #475569; margin-top: 2px;"><?php echo htmlspecialchars($rep['notes']); ?></p>
                            <?php endif; ?>

                            <?php if (!empty($rep['filename'])): ?>
                                <form method="POST" action="backend/remove_report.php" onclick="event.stopPropagation();" onsubmit="return confirm('Remove this report?');">
                                    <input type="hidden" name="filename" value="<?php echo htmlspecialchars($rep['filename'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <button type="submit" class="btn-remove-report">Remove Report</button>
                                </form>
                            <?php endif; ?>

                            <div class="activity-entry-action">
                                <?php echo !empty($rep['is_approved']) ? 'Open item details →' : 'For checking & waiting for approval (Click to preview) →'; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div style="text-align: center; padding: 2rem 1rem; border: 1.5px dashed #cbd5e1; border-radius: 12px; color: var(--text-secondary); font-size: 0.86rem;">
                        No submitted reports linked to your account yet. <a href="report.php" style="color: var(--olfu-green); font-weight: 700;">Report an item &rarr;</a>
                    </div>
                <?php endif; ?>
            </div>

            <div class="activity-list" id="panelMyClaims" style="display: none;">
                <?php if (!empty($my_claims)): ?>
                    <?php foreach ($my_claims as $clm): ?>
                        <?php $clm_pill_cls = strtolower(str_replace(' ', '.', $clm['status'])); ?>
                        <div
                            class="activity-entry clickable"
                            role="button"
                            tabindex="0"
                            onclick="openActivityItemPreview(<?php echo htmlspecialchars(json_encode($clm['item_name']), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($clm['claim_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($clm['location'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($clm['date_label'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($clm['status'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, '', true, <?php echo (int) ($clm['id'] ?? 0); ?>)"
                            onkeydown="if(event.key === 'Enter' || event.key === ' ') { event.preventDefault(); this.click(); }">
                            <div class="activity-entry-top">
                                <strong style="font-size: 0.95rem; color: var(--text-primary);"><?php echo htmlspecialchars($clm['item_name']); ?></strong>
                                <span class="activity-pill <?php echo htmlspecialchars($clm_pill_cls); ?>">
                                    <?php echo htmlspecialchars($clm['status']); ?>
                                </span>
                            </div>
                            <div style="font-size: 0.78rem; color: var(--text-secondary);">
                                📍 <?php echo htmlspecialchars($clm['location']); ?> &nbsp;•&nbsp; 🕒 <?php echo htmlspecialchars($clm['date_label']); ?>
                            </div>
                            <?php if (!empty($clm['notes'])): ?>
                                <p style="font-size: 0.8rem; color: #475569; margin-top: 2px;"><?php echo htmlspecialchars($clm['notes']); ?></p>
                            <?php endif; ?>

                            <?php if (strtoupper(trim($clm['status'])) === 'PENDING' && !empty($clm['id'])): ?>
                                <form method="POST" action="backend/cancel_claim.php" onclick="event.stopPropagation();" onsubmit="return confirm('Cancel this pending claim?');">
                                    <input type="hidden" name="claim_id" value="<?php echo (int) $clm['id']; ?>">
                                    <button type="submit" class="btn-cancel-claim">Cancel Claim</button>
                                </form>
                            <?php endif; ?>

                            <div class="activity-entry-action">Open item details →</div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div style="text-align: center; padding: 2rem 1rem; border: 1.5px dashed #cbd5e1; border-radius: 12px; color: var(--text-secondary); font-size: 0.86rem;">
                        You haven't submitted any recovery claims yet. Browse the feed below and click <strong>Claim Item</strong> when you spot yours.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Image lightbox modal -->
    <div id="imageLightboxModal" class="modal" onclick="handleLightboxBackdropClick(event)">
        <div class="glass-panel modal-content lightbox-card">
            <button type="button" class="close-btn" onclick="closeImageLightbox()" aria-label="Close image preview">&times;</button>
            <div style="display: flex; align-items: center; gap: 0.6rem; flex-wrap: wrap;">
                <span id="lightboxBadge" class="badge badge-lost" style="position: static;">LOST</span>
                <h3 id="lightboxTitle" style="color: var(--text-primary); font-size: 1.15rem; font-weight: 800; text-transform: capitalize;">Item Preview</h3>
            </div>

            <div class="lightbox-img-box" id="lightboxImgBox">
                <img id="lightboxImage" src="" alt="Expanded item preview">
            </div>

            <div class="lightbox-meta">
                <div class="location-badge" style="margin: 0;">
                    <span>📍</span>
                    <span id="lightboxLocation">Building</span>
                </div>
                <span id="lightboxTimestamp" class="submitted-timestamp">🕒 Date &amp; Time</span>
            </div>

            <a id="lightboxClaimLink" href="#" class="btn-claim" style="display: block; text-align: center; text-decoration: none;">
                Claim Item
            </a>
            <div id="lightboxOwnerTag" class="owner-post-tag" style="display: none;">
                Reported by You
            </div>

            <form id="lightboxRemoveReportForm" method="POST" action="backend/remove_report.php" style="display: none; margin-top: 0.45rem;" onsubmit="return confirm('Remove this report?');">
                <input type="hidden" name="filename" id="lightboxRemoveReportFilenameInput" value="">
                <button type="submit" class="btn-remove-report" style="width: 100%; text-align: center; padding: 0.68rem;">
                    Remove Report
                </button>
            </form>

            <form id="lightboxCancelClaimForm" method="POST" action="backend/cancel_claim.php" style="display: none;" onsubmit="return confirm('Cancel this pending claim?');">
                <input type="hidden" name="claim_id" id="lightboxClaimIdInput" value="">
                <button type="submit" class="btn-cancel-claim" style="width: 100%; text-align: center; padding: 0.68rem;">
                    Cancel Claim
                </button>
            </form>
        </div>
    </div>

    <!-- Help desk contact modal -->
    <div id="contactModal" class="modal" onclick="if(event.target === this) closeContactModal();">
        <div class="glass-panel modal-content">
            <button type="button" class="close-btn" onclick="closeContactModal()">&times;</button>
            <h3 style="color: var(--olfu-green); font-size: 1.15rem; margin-bottom: 0.6rem;">📞 Campus Help Desk</h3>
            <p style="font-size: 0.84rem; color: #64748b; line-height: 1.5; margin-bottom: 1rem;">For immediate concerns regarding lost valuables (wallets, laptops, phones), reach out directly to campus units:</p>
            <div style="display: flex; flex-direction: column; gap: 0.75rem; font-size: 0.84rem;">
                <div style="background: var(--olfu-light); padding: 0.75rem; border-radius: 8px;">
                    <strong>🛡️ Main Guard Desk (Sumulong Gate):</strong><br>
                    Mon - Sat: 7:00 AM – 7:00 PM<br>
                    Location: Main Gate 1 Security Counter
                </div>
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 0.75rem; border-radius: 8px;">
                    <strong>🏛️ Office of Student Affairs (OSA):</strong><br>
                    Email: <span style="color: var(--olfu-green); font-weight: 600;">osa.antipolo@fatima.edu.ph</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Claiming guidelines modal -->
    <div id="guidelinesModal" class="modal" onclick="if(event.target === this) closeGuidelinesModal();">
        <div class="glass-panel modal-content">
            <button type="button" class="close-btn" onclick="closeGuidelinesModal()">&times;</button>
            <h3 style="color: var(--olfu-green); font-size: 1.15rem; margin-bottom: 0.6rem;">📋 Claiming Guidelines</h3>
            <ul style="padding-left: 1.2rem; font-size: 0.84rem; color: #475569; display: flex; flex-direction: column; gap: 0.5rem; line-height: 1.45;">
                <li><strong>Valid ID Required:</strong> Always present your official OLFU Student ID or Faculty RFID card.</li>
                <li><strong>Proof of Ownership:</strong> Be ready to unlock electronic devices or identify unique marks (stickers, case scratches, inside items).</li>
                <li><strong>Turnover Period:</strong> Unclaimed items are securely logged and stored at the Security Desk for 60 days before institutional review.</li>
            </ul>
        </div>
    </div>

    <!-- Zoomable and pannable campus map modal -->
    <div id="buildingsModal" class="modal" onclick="if(event.target === this) closeBuildingsModal();">
        <div class="glass-panel modal-content">
            <button type="button" class="close-btn" onclick="closeBuildingsModal()">&times;</button>
            <h3 style="color: var(--olfu-green); font-size: 1.15rem; margin-bottom: 0.4rem;">🗺️ Antipolo Campus Map &amp; Directory</h3>
            <p class="zoom-instruction">🔍 Click the map to zoom in, then click and drag to pan across different areas.</p>
            
            <div class="campus-map-wrapper" id="mapWrapper">
                <img src="frontend/assets/images/OLFU Antipolo Campus Map.jpg" alt="OLFU Antipolo Campus Map" class="campus-map-img" id="mapImage">
            </div>

            <div style="background: var(--olfu-light); border: 1px solid #bbf7d0; padding: 0.85rem 1rem; border-radius: 10px; font-size: 0.82rem; color: #004428; line-height: 1.45;">
                💡 <strong>Tip:</strong> All items recovered from any building listed above are logged and secured at the <strong>Main Security Desk (Gate 1)</strong>.
            </div>
        </div>
    </div>

    <script>
        // Sidebar and modal toggle helpers
        function openSidebar() {
            document.getElementById('sidebarDrawer').classList.add('active');
            document.getElementById('sidebarOverlay').classList.add('active');
        }

        function closeSidebar() {
            document.getElementById('sidebarDrawer').classList.remove('active');
            document.getElementById('sidebarOverlay').classList.remove('active');
        }

        function openContactModal() {
            document.getElementById('contactModal').style.display = 'flex';
        }

        function closeContactModal() {
            document.getElementById('contactModal').style.display = 'none';
        }

        function openGuidelinesModal() {
            document.getElementById('guidelinesModal').style.display = 'flex';
        }

        function closeGuidelinesModal() {
            document.getElementById('guidelinesModal').style.display = 'none';
        }

        function openBuildingsModal() {
            document.getElementById('buildingsModal').style.display = 'flex';
            resetMapTransform();
        }

        function closeBuildingsModal() {
            document.getElementById('buildingsModal').style.display = 'none';
            resetMapTransform();
        }

        const sidebarOverlayEl = document.getElementById('sidebarOverlay');
        if (sidebarOverlayEl) {
            sidebarOverlayEl.addEventListener('click', closeSidebar);
        }

        [
            { id: 'contactModal', closeFn: closeContactModal },
            { id: 'guidelinesModal', closeFn: closeGuidelinesModal },
            { id: 'buildingsModal', closeFn: closeBuildingsModal },
            { id: 'myActivityModal', closeFn: closeMyActivityModal },
            { id: 'imageLightboxModal', closeFn: closeImageLightbox }
        ].forEach(({ id, closeFn }) => {
            const modalEl = document.getElementById(id);
            if (modalEl) {
                modalEl.addEventListener('click', function(event) {
                    if (event.target === modalEl) {
                        closeFn();
                    }
                });
            }
        });

        // User profile dropdown toggle
        const userGreetingBtn = document.getElementById('userGreetingBtn');
        const userDropdownMenu = document.getElementById('userDropdownMenu');

        function closeUserDropdown() {
            if (userDropdownMenu && userGreetingBtn) {
                userDropdownMenu.classList.remove('active');
                userGreetingBtn.classList.remove('open');
                userGreetingBtn.setAttribute('aria-expanded', 'false');
            }
        }

        if (userGreetingBtn && userDropdownMenu) {
            userGreetingBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                const isOpen = userDropdownMenu.classList.toggle('active');
                userGreetingBtn.classList.toggle('open', isOpen);
                userGreetingBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });

            document.addEventListener('click', function(e) {
                if (!userDropdownMenu.contains(e.target) && !userGreetingBtn.contains(e.target)) {
                    closeUserDropdown();
                }
            });
        }

        // My Reports & Claims modal logic
        const myActivityModal = document.getElementById('myActivityModal');
        const tabReportsBtn = document.getElementById('tabReportsBtn');
        const tabClaimsBtn = document.getElementById('tabClaimsBtn');
        const panelMyReports = document.getElementById('panelMyReports');
        const panelMyClaims = document.getElementById('panelMyClaims');

        function switchActivityTab(tabName) {
            const isClaims = tabName === 'claims';
            if (tabReportsBtn) tabReportsBtn.classList.toggle('active', !isClaims);
            if (tabClaimsBtn) tabClaimsBtn.classList.toggle('active', isClaims);
            if (panelMyReports) panelMyReports.style.display = isClaims ? 'none' : 'flex';
            if (panelMyClaims) panelMyClaims.style.display = isClaims ? 'flex' : 'none';
        }

        function openMyActivityModal(defaultTab = 'reports') {
            if (!myActivityModal) return;
            switchActivityTab(defaultTab);
            myActivityModal.style.display = 'flex';
        }

        function closeMyActivityModal() {
            if (myActivityModal) myActivityModal.style.display = 'none';
        }

        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.has('claim_cancel')) {
            openMyActivityModal('claims');
        } else if (urlParams.has('report_remove')) {
            openMyActivityModal('reports');
        }

        // Lightbox preview and Escape key handler
        const imageLightboxModal = document.getElementById('imageLightboxModal');
        const lightboxImgBox = document.getElementById('lightboxImgBox');
        const lightboxImage = document.getElementById('lightboxImage');
        const lightboxTitle = document.getElementById('lightboxTitle');
        const lightboxBadge = document.getElementById('lightboxBadge');
        const lightboxLocation = document.getElementById('lightboxLocation');
        const lightboxTimestamp = document.getElementById('lightboxTimestamp');
        const lightboxClaimLink = document.getElementById('lightboxClaimLink');
        const lightboxOwnerTag = document.getElementById('lightboxOwnerTag');
        const lightboxRemoveReportForm = document.getElementById('lightboxRemoveReportForm');
        const lightboxRemoveReportFilenameInput = document.getElementById('lightboxRemoveReportFilenameInput');
        const lightboxCancelClaimForm = document.getElementById('lightboxCancelClaimForm');
        const lightboxClaimIdInput = document.getElementById('lightboxClaimIdInput');

        function openImageLightbox(imgSrc, title, status, location, timestamp, claimUrl, isClaimed, isOwnPost, hasUserClaimed = false, ownPostLabel = 'Reported by You', isApproved = true, pendingClaimId = 0, reportFilename = '') {
            if (imgSrc) {
                lightboxImage.src = imgSrc;
                lightboxImage.alt = title;
                lightboxImgBox.style.display = 'flex';
            } else {
                lightboxImage.src = '';
                lightboxImgBox.style.display = 'none';
            }
            lightboxTitle.textContent = title;
            lightboxLocation.textContent = location;
            lightboxTimestamp.textContent = '🕒 ' + timestamp;

            const normalizedStatus = (status || 'LOST').toUpperCase();
            lightboxBadge.textContent = normalizedStatus;
            lightboxBadge.className = 'badge ' + (
                normalizedStatus === 'CLAIMED'
                    ? 'badge-claimed'
                    : (normalizedStatus === 'FOUND' ? 'badge-found' : 'badge-lost')
            );
            lightboxBadge.style.position = 'static';

            if (lightboxRemoveReportForm) {
                lightboxRemoveReportForm.style.display = 'none';
            }
            if (lightboxRemoveReportFilenameInput) {
                lightboxRemoveReportFilenameInput.value = '';
            }
            if (lightboxCancelClaimForm) {
                lightboxCancelClaimForm.style.display = 'none';
            }
            if (lightboxClaimIdInput) {
                lightboxClaimIdInput.value = '';
            }

            if (!isApproved) {
                lightboxClaimLink.style.display = 'none';
                lightboxOwnerTag.textContent = 'Pending Admin Approval — Not Yet on Live Feed';
                lightboxOwnerTag.style.display = 'block';
                if (reportFilename && lightboxRemoveReportForm && lightboxRemoveReportFilenameInput) {
                    lightboxRemoveReportFilenameInput.value = reportFilename;
                    lightboxRemoveReportForm.style.display = 'block';
                }
            } else if (isOwnPost || reportFilename) {
                lightboxClaimLink.style.display = 'none';
                lightboxOwnerTag.textContent = ownPostLabel;
                lightboxOwnerTag.style.display = 'block';
                if (reportFilename && lightboxRemoveReportForm && lightboxRemoveReportFilenameInput) {
                    lightboxRemoveReportFilenameInput.value = reportFilename;
                    lightboxRemoveReportForm.style.display = 'block';
                }
            } else if (hasUserClaimed && !isClaimed) {
                lightboxClaimLink.style.display = 'none';
                if (Number(pendingClaimId) > 0 && lightboxCancelClaimForm && lightboxClaimIdInput) {
                    lightboxOwnerTag.style.display = 'none';
                    lightboxClaimIdInput.value = String(pendingClaimId);
                    lightboxCancelClaimForm.style.display = 'block';
                } else {
                    lightboxOwnerTag.textContent = 'Claim Requested (Pending)';
                    lightboxOwnerTag.style.display = 'block';
                }
            } else {
                lightboxOwnerTag.style.display = 'none';
                lightboxClaimLink.style.display = 'block';
                lightboxClaimLink.href = claimUrl;
                lightboxClaimLink.textContent = isClaimed ? 'Claimed (View Details)' : 'Claim Item';
                lightboxClaimLink.className = 'btn-claim' + (isClaimed ? ' claimed-btn' : '');
            }

            imageLightboxModal.style.display = 'flex';
        }

        function closeImageLightbox() {
            imageLightboxModal.style.display = 'none';
            lightboxImage.src = '';
            if (lightboxRemoveReportForm) {
                lightboxRemoveReportForm.style.display = 'none';
            }
            if (lightboxRemoveReportFilenameInput) {
                lightboxRemoveReportFilenameInput.value = '';
            }
            if (lightboxCancelClaimForm) {
                lightboxCancelClaimForm.style.display = 'none';
            }
        }

        function handleLightboxBackdropClick(event) {
            if (event.target === imageLightboxModal) {
                closeImageLightbox();
            }
        }

        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                const sidebarDrawer = document.getElementById('sidebarDrawer');
                if (sidebarDrawer && sidebarDrawer.classList.contains('active')) {
                    closeSidebar();
                }
                if (imageLightboxModal && imageLightboxModal.style.display === 'flex') {
                    closeImageLightbox();
                }
                if (myActivityModal && myActivityModal.style.display === 'flex') {
                    closeMyActivityModal();
                }
                const contactModal = document.getElementById('contactModal');
                if (contactModal && contactModal.style.display === 'flex') {
                    closeContactModal();
                }
                const guidelinesModal = document.getElementById('guidelinesModal');
                if (guidelinesModal && guidelinesModal.style.display === 'flex') {
                    closeGuidelinesModal();
                }
                const buildingsModal = document.getElementById('buildingsModal');
                if (buildingsModal && buildingsModal.style.display === 'flex') {
                    closeBuildingsModal();
                }
            }
        });

        // Feed search and status filtering
        const searchInput = document.getElementById('feedSearchInput');
        const clearSearchBtn = document.getElementById('clearSearchBtn');
        const filterPills = document.querySelectorAll('.filter-pill');
        const itemCards = document.querySelectorAll('#itemsGrid .item-card');
        const noMatchBox = document.getElementById('noMatchBox');
        const resetFiltersBtn = document.getElementById('resetFiltersBtn');

        let activeStatus = 'ALL';

        function applyFeedFilters() {
            if (!itemCards.length) return;

            const query = (searchInput ? searchInput.value : '').trim().toLowerCase();
            if (clearSearchBtn) {
                clearSearchBtn.classList.toggle('visible', query.length > 0);
            }

            let visibleCount = 0;

            itemCards.forEach(card => {
                const title = card.dataset.title || '';
                const location = card.dataset.location || '';
                const status = (card.dataset.status || 'LOST').toUpperCase();

                const matchesStatus = (activeStatus === 'ALL') || (status === activeStatus);
                const matchesQuery = !query || title.includes(query) || location.includes(query) || status.toLowerCase().includes(query);

                const showCard = matchesStatus && matchesQuery;
                card.style.display = showCard ? 'flex' : 'none';
                if (showCard) visibleCount++;
            });

            if (noMatchBox) {
                noMatchBox.style.display = visibleCount === 0 ? 'block' : 'none';
            }
        }

        function findMatchingFeedCard(itemName) {
            const target = (itemName || '').trim().toLowerCase();
            if (!target || !itemCards.length) return null;

            for (const card of itemCards) {
                const cardTitle = (card.dataset.title || '').trim();
                if (cardTitle === target || cardTitle.includes(target) || target.includes(cardTitle)) {
                    return card;
                }
            }
            return null;
        }

        function openActivityItemPreview(itemName, fallbackUrl, fallbackLocation, fallbackDate, fallbackStatus, fallbackImg = '', isApproved = true, claimId = 0, reportFilename = '') {
            closeMyActivityModal();

            const matchedCard = isApproved ? findMatchingFeedCard(itemName) : null;
            if (matchedCard) {
                const imgEl = matchedCard.querySelector('.card-img-wrapper img');
                const titleEl = matchedCard.querySelector('.card-content h3');
                const locEl = matchedCard.querySelector('.card-content .building-name');
                const timeEl = matchedCard.querySelector('.card-content .submitted-timestamp');
                const ownerTag = matchedCard.querySelector('.card-content .owner-post-tag');

                const imgSrc = imgEl ? imgEl.getAttribute('src') : (fallbackImg || '');
                const title = titleEl ? titleEl.textContent.trim() : (itemName || 'Item');
                const status = (matchedCard.dataset.status || fallbackStatus || 'LOST').toUpperCase();
                const location = locEl ? locEl.textContent.trim() : (fallbackLocation || 'OLFU Antipolo Campus');
                const timestamp = timeEl ? timeEl.textContent.replace(/^🕒\s*/, '').trim() : (fallbackDate || 'Submitted on record');
                const claimUrl = fallbackUrl || ('backend/claim_item.php?item=' + encodeURIComponent(title));
                const isClaimed = status === 'CLAIMED';
                const tagText = ownerTag ? ownerTag.textContent.trim() : '';
                const isOwnPost = tagText.toLowerCase().includes('reported by you');
                const hasUserClaimed = tagText.toLowerCase().includes('claim requested');
                const ownPostLabel = isOwnPost ? tagText : 'Reported by You';
                const cardPendingClaimId = Number(matchedCard.dataset.pendingClaimId || 0);
                const normFallbackStatus = (fallbackStatus || '').toUpperCase();
                const resolvedPendingClaimId = cardPendingClaimId > 0
                    ? cardPendingClaimId
                    : ((normFallbackStatus === 'PENDING' && Number(claimId) > 0) ? Number(claimId) : 0);
                const resolvedReportFilename = reportFilename || (matchedCard.dataset.reportFilename || '');

                openImageLightbox(imgSrc, title, status, location, timestamp, claimUrl, isClaimed, isOwnPost, hasUserClaimed, ownPostLabel, true, resolvedPendingClaimId, resolvedReportFilename);
                return;
            }

            const normStatus = (fallbackStatus || 'PENDING APPROVAL').toUpperCase();
            if (!isApproved || normStatus === 'PENDING APPROVAL') {
                openImageLightbox(
                    fallbackImg || '',
                    itemName || 'Item',
                    normStatus,
                    fallbackLocation || 'OLFU Antipolo Campus',
                    fallbackDate || 'Submitted on record',
                    '',
                    false,
                    true,
                    false,
                    'Pending Admin Approval — Not Yet on Live Feed',
                    false,
                    0,
                    reportFilename || ''
                );
                return;
            }

            if (fallbackUrl) {
                window.location.href = fallbackUrl;
            }
        }

        if (searchInput) {
            searchInput.addEventListener('input', applyFeedFilters);
        }

        if (clearSearchBtn && searchInput) {
            clearSearchBtn.addEventListener('click', function() {
                searchInput.value = '';
                applyFeedFilters();
                searchInput.focus();
            });
        }

        filterPills.forEach(pill => {
            pill.addEventListener('click', function() {
                filterPills.forEach(btn => btn.classList.remove('active'));
                this.classList.add('active');
                activeStatus = this.dataset.status || 'ALL';
                applyFeedFilters();
            });
        });

        if (resetFiltersBtn) {
            resetFiltersBtn.addEventListener('click', function() {
                if (searchInput) searchInput.value = '';
                activeStatus = 'ALL';
                filterPills.forEach(btn => {
                    btn.classList.toggle('active', btn.dataset.status === 'ALL');
                });
                applyFeedFilters();
            });
        }

        // Campus map zoom and drag-to-pan controls
        const mapWrapper = document.getElementById('mapWrapper');
        const mapImage = document.getElementById('mapImage');

        let isZoomed = false;
        let scale = 1;
        let pointX = 0;
        let pointY = 0;
        let startX = 0;
        let startY = 0;
        let isDragging = false;

        function setTransform() {
            mapImage.style.transform = `translate(${pointX}px, ${pointY}px) scale(${scale})`;
        }

        function resetMapTransform() {
            isZoomed = false;
            scale = 1;
            pointX = 0;
            pointY = 0;
            mapWrapper.classList.remove('zoomed');
            setTransform();
        }

        mapWrapper.addEventListener('click', function(e) {
            if (isDragging) return;

            if (!isZoomed) {
                scale = 2.5;
                isZoomed = true;
                mapWrapper.classList.add('zoomed');
            } else {
                resetMapTransform();
            }
        });

        mapImage.addEventListener('mousedown', function(e) {
            if (!isZoomed) return;
            e.preventDefault();
            isDragging = false;
            startX = e.clientX - pointX;
            startY = e.clientY - pointY;

            function onMouseMove(e) {
                isDragging = true;
                pointX = e.clientX - startX;
                pointY = e.clientY - startY;
                setTransform();
            }

            function onMouseUp() {
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);
                setTimeout(() => { isDragging = false; }, 50);
            }

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        });
    </script>
</body>
</html>