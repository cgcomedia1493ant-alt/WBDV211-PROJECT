<?php
// Session and authentication setup
date_default_timezone_set('Asia/Manila');
session_start();

$is_authenticated = isset($_SESSION['user_id']) || isset($_SESSION['user_email']) || !empty($_SESSION['admin_logged_in']);

if (!$is_authenticated) {
    header("Location: backend/login/login.php");
    exit();
}

require_once __DIR__ . '/backend/mailer.php';

// Load existing items for duplicate and match hints
$data_file = __DIR__ . '/backend/admin/item_data.json';
$items_data = file_exists($data_file) ? (json_decode(file_get_contents($data_file), true) ?: []) : [];

$existing_items_hint = [];
foreach ($items_data as $fname => $meta) {
    if (!is_array($meta)) {
        continue;
    }
    $approval_state = strtolower((string) ($meta['approval_status'] ?? 'approved'));
    if ($approval_state === 'rejected') {
        continue;
    }
    $existing_items_hint[] = [
        'item_name'   => (string) ($meta['item_name'] ?? ''),
        'report_type' => strtoupper((string) ($meta['report_type'] ?? 'LOST')),
        'location'    => (string) ($meta['location'] ?? 'OLFU Antipolo Campus'),
    ];
}

$message = '';
$message_type = '';
$duplicate_warning_required = false;
$duplicate_names_list = [];

// Normalize multi-item $_FILES array structure
function normalizeMultiFileArray(array $file_post): array
{
    $normalized = [];
    if (!isset($file_post['name']) || !is_array($file_post['name'])) {
        return $normalized;
    }
    foreach ($file_post['name'] as $idx => $name) {
        $normalized[$idx] = [
            'name'     => $name,
            'type'     => $file_post['type'][$idx] ?? '',
            'tmp_name' => $file_post['tmp_name'][$idx] ?? '',
            'error'    => $file_post['error'][$idx] ?? UPLOAD_ERR_NO_FILE,
            'size'     => $file_post['size'][$idx] ?? 0,
        ];
    }
    return $normalized;
}

// Multi-item report submission and file upload handler
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post_statuses          = $_POST['status'] ?? [];
    $post_item_names        = $_POST['item_name'] ?? [];
    $post_buildings         = $_POST['building'] ?? [];
    $post_custom_buildings  = $_POST['custom_building'] ?? [];
    $post_location_details  = $_POST['location_detail'] ?? [];
    $confirm_dup            = !empty($_POST['confirm_duplicate']);
    $normalized_files       = normalizeMultiFileArray($_FILES['item_image'] ?? []);

    $max_file_bytes = 5 * 1024 * 1024; // 5MB per item photo
    $allowed_exts   = ['jpg', 'jpeg', 'png', 'webp'];

    $row_count = max(
        count((array) $post_item_names),
        count((array) $normalized_files)
    );

    $entries_to_process = [];
    for ($i = 0; $i < $row_count; $i++) {
        $raw_status   = trim((string) ($post_statuses[$i] ?? 'Lost'));
        $report_type  = (strtoupper($raw_status) === 'FOUND') ? 'FOUND' : 'LOST';
        $item_title   = trim((string) ($post_item_names[$i] ?? ''));
        $raw_building = trim((string) ($post_buildings[$i] ?? ''));
        $building     = ($raw_building === 'Others')
            ? trim((string) ($post_custom_buildings[$i] ?? ''))
            : $raw_building;
        $loc_detail   = trim((string) ($post_location_details[$i] ?? ''));
        $full_loc     = ($loc_detail !== '') ? ($building . ' (' . $loc_detail . ')') : $building;
        $file_item    = $normalized_files[$i] ?? null;

        $is_empty_row = ($item_title === '' && $raw_building === '' && $loc_detail === '' && (!$file_item || ($file_item['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE));
        if ($is_empty_row && $i > 0) {
            continue;
        }

        $entries_to_process[] = [
            'index'        => $i + 1,
            'report_type'  => $report_type,
            'item_title'   => $item_title,
            'building'     => $building,
            'full_location'=> $full_loc,
            'file'         => $file_item,
        ];
    }

    if (empty($entries_to_process)) {
        $message = 'Please add at least one item to submit.';
        $message_type = 'error';
    } else {
        $validation_error = '';

        foreach ($entries_to_process as $entry) {
            $item_num  = $entry['index'];
            $file_item = $entry['file'];

            if ($entry['item_title'] === '' || $entry['building'] === '') {
                $validation_error = 'Item #' . $item_num . ': Please provide both the item name and campus building/area.';
                break;
            }
            if (!$file_item || ($file_item['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $validation_error = 'Item #' . $item_num . ' ("' . htmlspecialchars($entry['item_title'], ENT_QUOTES, 'UTF-8') . '"): Please attach a photo for verification.';
                break;
            }
            if (($file_item['size'] ?? 0) > $max_file_bytes) {
                $validation_error = 'Item #' . $item_num . ' ("' . htmlspecialchars($entry['item_title'], ENT_QUOTES, 'UTF-8') . '"): Image exceeds the 5MB limit.';
                break;
            }

            $file_tmp  = $file_item['tmp_name'];
            $file_name = preg_replace('/[^a-zA-Z0-9_\.-]/', '_', basename((string) $file_item['name']));
            $file_ext  = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            $img_info  = @getimagesize($file_tmp);

            if (!in_array($file_ext, $allowed_exts, true) || $img_info === false) {
                $validation_error = 'Item #' . $item_num . ' ("' . htmlspecialchars($entry['item_title'], ENT_QUOTES, 'UTF-8') . '"): Please upload a valid JPG, PNG, or WEBP image.';
                break;
            }

            $norm_title = strtolower(preg_replace('/\s+/', ' ', $entry['item_title']));
            foreach ($existing_items_hint as $ex) {
                $ex_norm = strtolower(preg_replace('/\s+/', ' ', trim($ex['item_name'])));
                if ($ex_norm !== '' && $ex_norm === $norm_title && $ex['report_type'] === $entry['report_type']) {
                    $duplicate_names_list[] = $entry['item_title'] . ' (' . $entry['report_type'] . ')';
                    break;
                }
            }
        }

        if ($validation_error !== '') {
            $message = $validation_error;
            $message_type = 'error';
        } elseif (!empty($duplicate_names_list) && !$confirm_dup) {
            $duplicate_warning_required = true;
            $message = 'Similar entries already exist for: ' . htmlspecialchars(implode(', ', array_unique($duplicate_names_list)), ENT_QUOTES, 'UTF-8') . '. Please check the feed or tick the confirmation box below to submit all items anyway.';
            $message_type = 'error';
        } else {
            $upload_dir = 'uploads/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }

            $reporter_id    = $_SESSION['user_id'] ?? null;
            $reporter_email = trim((string) ($_SESSION['user_email'] ?? ''));
            $reporter_name  = trim((string) ($_SESSION['user_name'] ?? (!empty($_SESSION['admin_logged_in']) ? 'Custodian' : 'Student')));

            if (!isset($_SESSION['my_reported_files']) || !is_array($_SESSION['my_reported_files'])) {
                $_SESSION['my_reported_files'] = [];
            }

            $saved_count = 0;
            $saved_titles = [];
            $upload_failed_item = '';

            foreach ($entries_to_process as $seq => $entry) {
                $file_item = $entry['file'];
                $file_tmp  = $file_item['tmp_name'];
                $file_name = preg_replace('/[^a-zA-Z0-9_\.-]/', '_', basename((string) $file_item['name']));
                $file_ext  = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

                $clean_title  = preg_replace('/[^a-zA-Z0-9_-]/', '', str_replace(' ', '_', $entry['item_title']));
                $new_filename = time() . '_' . ($seq + 1) . '_' . $clean_title . '.' . $file_ext;
                $destination  = $upload_dir . $new_filename;

                if (move_uploaded_file($file_tmp, $destination)) {
                    $items_data[$new_filename] = [
                        'item_name'       => $entry['item_title'],
                        'status'          => 'PENDING APPROVAL',
                        'approval_status' => 'pending',
                        'report_type'     => $entry['report_type'],
                        'location'        => $entry['full_location'],
                        'user_id'         => $reporter_id,
                        'reporter_email'  => $reporter_email,
                        'reporter_name'   => $reporter_name,
                        'submitted_at'    => date('c')
                    ];

                    if (!in_array($new_filename, $_SESSION['my_reported_files'], true)) {
                        $_SESSION['my_reported_files'][] = $new_filename;
                    }

                    $saved_count++;
                    $saved_titles[] = $entry['item_title'];
                } else {
                    $upload_failed_item = $entry['item_title'];
                    break;
                }
            }

            if ($saved_count > 0) {
                file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));
            }

            if ($upload_failed_item !== '' && $saved_count === 0) {
                $message = 'File upload failed for "' . htmlspecialchars($upload_failed_item, ENT_QUOTES, 'UTF-8') . '". Please verify folder permissions.';
                $message_type = 'error';
            } else {
                $student_mail_sent = false;
                if ($reporter_email !== '' && filter_var($reporter_email, FILTER_VALIDATE_EMAIL) && $saved_count > 0) {
                    $summary_label = ($saved_count === 1)
                        ? $saved_titles[0]
                        : ($saved_count . ' items (' . implode(', ', $saved_titles) . ')');
                    $student_mail_sent = sendReportPendingEmail(
                        $reporter_email,
                        $reporter_name,
                        $summary_label,
                        $entries_to_process[0]['report_type'],
                        $entries_to_process[0]['full_location']
                    );
                }

                $count_text = ($saved_count === 1) ? '1 item report' : ($saved_count . ' item reports');
                $mail_note  = $student_mail_sent ? ' A confirmation email has been sent to your inbox.' : '';
                $fail_note  = ($upload_failed_item !== '')
                    ? ' (Stopped before "' . htmlspecialchars($upload_failed_item, ENT_QUOTES, 'UTF-8') . '" due to an upload error.)'
                    : '';

                $message = $count_text . ' submitted!' . $mail_note . ' Your item(s) are now for checking and waiting to be approved before appearing on the live feed.' . $fail_note;
                $message_type = 'success';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- Page metadata and iPhone viewport-fit support -->
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Report Item(s) - OLFU Lost & Found Portal</title>
    <style>
        /* Theme variables, background glow, and base styles */
        :root {
            --olfu-green: #005a36;
            --olfu-hover: #004428;
            --olfu-gold: #f4c430;
            --olfu-light: #e8f5e9;
            --bg: #f3f7f5;
            --card-bg: #ffffff;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --border-color: #cbd5e1;
            --shadow-elevated: 0 20px 45px -12px rgba(0, 68, 40, 0.14), 0 8px 20px -6px rgba(15, 23, 42, 0.06);
            --shadow-card: 0 10px 26px -6px rgba(0, 90, 54, 0.08), 0 3px 10px -2px rgba(15, 23, 42, 0.04);
            --shadow-soft: 0 6px 18px -4px rgba(15, 23, 42, 0.07);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            -webkit-tap-highlight-color: transparent;
        }

        html, body {
            overflow-x: hidden;
            width: 100%;
            background-color: var(--bg);
            background-image:
                radial-gradient(circle at 12% 8%, rgba(0, 90, 54, 0.08) 0%, transparent 42%),
                radial-gradient(circle at 88% 18%, rgba(244, 196, 48, 0.11) 0%, transparent 38%);
            color: var(--text-main);
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
        }

        /* Sticky navbar with iPhone safe-area-inset-top support */
        .navbar {
            background: linear-gradient(135deg, rgba(0, 90, 54, 0.97) 0%, rgba(0, 68, 40, 0.99) 100%);
            padding: calc(0.78rem + env(safe-area-inset-top)) 0 0.78rem;
            box-shadow: 0 8px 24px rgba(0, 57, 6, 0.22);
            border-bottom: 2px solid rgba(244, 196, 48, 0.55);
            width: 100%;
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .nav-container {
            max-width: 1040px;
            margin: auto;
            padding: 0 0.9rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.5rem;
        }

        .brand-link {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: #ffffff;
            min-width: 0;
            flex-shrink: 1;
        }

        .logo-circle {
            width: 42px;
            height: 42px;
            background: #ffffff;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 2px solid var(--olfu-gold);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.24);
            overflow: hidden;
            flex-shrink: 0;
        }

        .logo-circle img {
            width: 32px;
            height: 32px;
            object-fit: contain;
        }

        .brand-text {
            display: flex;
            flex-direction: column;
            justify-content: center;
            min-width: 0;
        }

        .brand-title {
            font-size: 1.15rem;
            font-weight: 800;
            letter-spacing: 0.5px;
            line-height: 1;
            white-space: nowrap;
            text-shadow: 0 1px 3px rgba(0, 0, 0, 0.25);
        }

        .brand-campus {
            font-size: 0.72rem;
            color: var(--olfu-gold);
            font-weight: 700;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            margin-top: 2px;
            white-space: nowrap;
        }

        .btn-back {
            color: #ffffff;
            text-decoration: none;
            font-size: 0.82rem;
            font-weight: 700;
            padding: 0.5rem 0.9rem;
            border-radius: 9px;
            background: rgba(255, 255, 255, 0.16);
            border: 1px solid rgba(255, 255, 255, 0.34);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
            transition: all 0.2s ease;
            white-space: nowrap;
            flex-shrink: 0;
        }

        .btn-back:hover {
            background: rgba(255, 255, 255, 0.26);
            border-color: var(--olfu-gold);
            transform: translateY(-1.5px);
            box-shadow: 0 6px 16px rgba(0, 0, 0, 0.22);
        }

        /* Main form card, alerts, and multi-item block styles */
        .page-container {
            max-width: 820px;
            width: 100%;
            margin: 1.75rem auto;
            padding: 0 1rem;
            flex-grow: 1;
        }

        .form-card {
            background: #ffffff;
            border-radius: 20px;
            padding: 2.15rem 1.65rem;
            box-shadow: var(--shadow-elevated);
            border: 1px solid rgba(203, 213, 225, 0.72);
            position: relative;
            width: 100%;
        }

        .form-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 5px;
            background: linear-gradient(90deg, var(--olfu-green), var(--olfu-gold), var(--olfu-green));
            border-radius: 20px 20px 0 0;
        }

        .form-header {
            margin-bottom: 1.5rem;
        }

        .form-header h1 {
            color: var(--olfu-green);
            font-size: 1.5rem;
            font-weight: 800;
            letter-spacing: -0.2px;
            margin-bottom: 0.35rem;
        }

        .form-header p {
            color: var(--text-muted);
            font-size: 0.88rem;
            line-height: 1.55;
        }

        .alert-box {
            padding: 0.9rem 1.15rem;
            border-radius: 12px;
            font-size: 0.88rem;
            font-weight: 600;
            margin-bottom: 1.5rem;
            box-shadow: var(--shadow-soft);
            word-break: break-word;
        }

        .alert-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #b91c1c;
        }

        .alert-success {
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            color: #047857;
        }

        .items-stack {
            display: flex;
            flex-direction: column;
            gap: 1.35rem;
        }

        .item-entry-card {
            border: 1px solid #dbe4ee;
            border-radius: 16px;
            padding: 1.25rem;
            background: linear-gradient(180deg, #ffffff 0%, #f9fbfb 100%);
            box-shadow: var(--shadow-card);
            display: flex;
            flex-direction: column;
            gap: 1.05rem;
            transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
        }

        .item-entry-card:hover {
            border-color: rgba(0, 90, 54, 0.28);
            box-shadow: 0 14px 30px -8px rgba(0, 90, 54, 0.12), 0 4px 12px -2px rgba(15, 23, 42, 0.05);
        }

        .item-entry-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            padding-bottom: 0.65rem;
            border-bottom: 1px solid #e2e8f0;
        }

        .item-entry-badge {
            display: inline-flex;
            align-items: center;
            font-size: 0.76rem;
            font-weight: 800;
            color: var(--olfu-green);
            background: var(--olfu-light);
            border: 1px solid rgba(0, 90, 54, 0.18);
            padding: 0.26rem 0.72rem;
            border-radius: 999px;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            box-shadow: 0 2px 6px rgba(0, 90, 54, 0.08);
        }

        .btn-remove-item {
            background: #fef2f2;
            color: #b91c1c;
            border: 1px solid #fecaca;
            border-radius: 8px;
            padding: 0.42rem 0.78rem;
            font-size: 0.78rem;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 2px 6px rgba(185, 28, 28, 0.08);
            transition: all 0.18s ease;
        }

        .btn-remove-item:hover {
            background: #fee2e2;
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(185, 28, 28, 0.14);
        }

        /* Hidden until an image is selected/dragged on the current item */
        .btn-add-item {
            display: none;
            background: linear-gradient(135deg, #f0fdf4 0%, var(--olfu-light) 100%);
            color: var(--olfu-green);
            border: 1.5px dashed rgba(0, 90, 54, 0.55);
            border-radius: 12px;
            padding: 0.82rem 1rem;
            font-size: 0.88rem;
            font-weight: 800;
            cursor: pointer;
            width: 100%;
            box-shadow: 0 6px 16px -4px rgba(0, 90, 54, 0.14);
            transition: all 0.2s ease;
        }

        .btn-add-item.visible {
            display: block;
        }

        .btn-add-item:hover {
            background: #dcfce7;
            transform: translateY(-1.5px);
            box-shadow: 0 10px 20px -5px rgba(0, 90, 54, 0.2);
        }

        .match-hint-box {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #92400e;
            padding: 0.75rem 0.95rem;
            border-radius: 11px;
            font-size: 0.82rem;
            line-height: 1.45;
            box-shadow: 0 4px 12px rgba(146, 64, 14, 0.08);
            display: none;
        }

        .match-hint-box.visible {
            display: block;
        }

        .confirm-dup-box {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 0.8rem 0.95rem;
            border-radius: 11px;
            font-size: 0.84rem;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(153, 27, 27, 0.08);
            display: flex;
            align-items: flex-start;
            gap: 0.55rem;
        }

        .confirm-dup-box input[type="checkbox"] {
            width: 18px;
            height: 18px;
            flex-shrink: 0;
            margin-top: 2px;
            cursor: pointer;
        }

        /* Form inputs (16px font-size prevents iOS Safari input auto-zoom) */
        .report-form {
            display: flex;
            flex-direction: column;
            gap: 1.25rem;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
        }

        .form-group label {
            font-size: 0.76rem;
            font-weight: 700;
            color: #334155;
            text-transform: uppercase;
            letter-spacing: 0.55px;
        }

        .form-group input,
        .form-group select {
            padding: 0.78rem 0.92rem;
            border: 1.5px solid var(--border-color);
            border-radius: 11px;
            font-size: 16px;
            color: var(--text-main);
            outline: none;
            background: #ffffff;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.03);
            transition: all 0.2s ease;
            width: 100%;
        }

        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--olfu-green);
            box-shadow: 0 0 0 4px rgba(0, 90, 54, 0.12), 0 6px 14px rgba(0, 90, 54, 0.08);
        }

        .file-dropzone {
            border: 2px dashed #cbd5e1;
            border-radius: 14px;
            padding: 1.65rem 1.2rem;
            text-align: center;
            background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
            box-shadow: inset 0 1px 4px rgba(15, 23, 42, 0.04), 0 6px 16px -6px rgba(15, 23, 42, 0.08);
            cursor: pointer;
            transition: all 0.2s ease;
            position: relative;
        }

        .file-dropzone:hover,
        .file-dropzone.dragover {
            border-color: var(--olfu-green);
            background: linear-gradient(180deg, #f0fdf4 0%, var(--olfu-light) 100%);
            box-shadow: 0 10px 22px -6px rgba(0, 90, 54, 0.16);
            transform: translateY(-1px);
        }

        .file-dropzone.has-image {
            display: none;
        }

        .file-dropzone input[type="file"] {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            opacity: 0;
            cursor: pointer;
        }

        .dropzone-icon {
            font-size: 2rem;
            margin-bottom: 0.35rem;
            filter: drop-shadow(0 4px 8px rgba(15, 23, 42, 0.12));
        }

        .dropzone-text {
            font-size: 0.88rem;
            font-weight: 700;
            color: var(--text-main);
        }

        .dropzone-sub {
            font-size: 0.76rem;
            color: var(--text-muted);
            margin-top: 4px;
        }

        .file-selected-name {
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--olfu-green);
            word-break: break-all;
        }

        .image-preview-wrap {
            display: none;
            margin-top: 0.35rem;
            padding: 1.05rem;
            border: 1px solid #d8e2ec;
            border-radius: 16px;
            background:
                radial-gradient(circle at top, rgba(0, 90, 54, 0.05) 0%, transparent 65%),
                linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
            box-shadow: 0 14px 30px -8px rgba(0, 68, 40, 0.13), 0 4px 12px -2px rgba(15, 23, 42, 0.05);
            text-align: center;
            transition: box-shadow 0.22s ease, transform 0.22s ease;
        }

        .image-preview-wrap.visible {
            display: block;
        }

        .image-preview-wrap img {
            max-width: 100%;
            max-height: 225px;
            width: auto;
            height: auto;
            object-fit: contain;
            border-radius: 10px;
            filter: drop-shadow(0 10px 18px rgba(15, 23, 42, 0.14));
            transition: transform 0.22s ease;
        }

        .image-preview-wrap:hover img {
            transform: scale(1.02);
        }

        .preview-footer {
            margin-top: 0.85rem;
            padding-top: 0.75rem;
            border-top: 1px solid #e2e8f0;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.6rem;
        }

        .btn-change-photo {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: linear-gradient(135deg, #ffffff 0%, #f1f5f9 100%);
            color: var(--olfu-green);
            border: 1.5px solid var(--olfu-green);
            border-radius: 999px;
            padding: 0.52rem 1.15rem;
            font-size: 0.82rem;
            font-weight: 800;
            letter-spacing: 0.35px;
            cursor: pointer;
            box-shadow: 0 6px 14px -3px rgba(0, 90, 54, 0.18);
            transition: all 0.2s ease;
        }

        .btn-change-photo:hover {
            background: linear-gradient(135deg, var(--olfu-green) 0%, var(--olfu-hover) 100%);
            color: #ffffff;
            transform: translateY(-1.5px);
            box-shadow: 0 9px 18px -3px rgba(0, 90, 54, 0.28);
        }

        /* Submit button, footer with safe-area bottom, and mobile breakpoints */
        .btn-submit {
            background: linear-gradient(135deg, var(--olfu-green) 0%, var(--olfu-hover) 100%);
            color: #ffffff;
            padding: 0.95rem 1.1rem;
            border: none;
            border-radius: 12px;
            font-size: 0.96rem;
            font-weight: 800;
            letter-spacing: 0.45px;
            cursor: pointer;
            margin-top: 0.45rem;
            box-shadow: 0 10px 24px -4px rgba(0, 90, 54, 0.34), 0 4px 10px -2px rgba(0, 68, 40, 0.18);
            transition: all 0.2s ease;
            width: 100%;
        }

        .btn-submit:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 28px -4px rgba(0, 90, 54, 0.42), 0 6px 14px -2px rgba(0, 68, 40, 0.22);
        }

        .page-footer {
            background: #ffffff;
            padding: 1.25rem 1rem calc(1.25rem + env(safe-area-inset-bottom));
            text-align: center;
            font-size: 0.78rem;
            color: var(--text-muted);
            border-top: 1px solid #e2e8f0;
            box-shadow: 0 -4px 16px rgba(15, 23, 42, 0.04);
            margin-top: auto;
            width: 100%;
        }

        @media screen and (max-width: 640px) {
            .page-container {
                margin: 1.15rem auto 1.5rem;
                padding: 0 0.85rem;
            }

            .form-row {
                grid-template-columns: 1fr;
                gap: 0.9rem;
            }

            .form-card {
                padding: 1.4rem 1rem;
                border-radius: 16px;
            }

            .form-header h1 {
                font-size: 1.3rem;
            }

            .item-entry-card {
                padding: 1rem;
                border-radius: 14px;
            }

            .brand-title {
                font-size: 1rem;
            }

            .brand-campus {
                font-size: 0.66rem;
            }

            .btn-back {
                font-size: 0.78rem;
                padding: 0.46rem 0.72rem;
            }
        }
    </style>
</head>
<body>

    <!-- Top header bar -->
    <header class="navbar">
        <div class="nav-container">
            <a href="index.php" class="brand-link">
                <div class="logo-circle">
                    <img src="frontend/assets/images/OLFU LOGO.png" alt="OLFU Seal">
                </div>
                <div class="brand-text">
                    <div class="brand-title">OLFU ANTIPOLO</div>
                    <div class="brand-campus">Lost & Found Portal</div>
                </div>
            </a>
            <a href="index.php" class="btn-back">&larr; Home Feed</a>
        </div>
    </header>

    <!-- Main multi-item report form container -->
    <main class="page-container">
        <section class="form-card">
            <div class="form-header">
                <h1>Report Belonging(s)</h1>
                <p>Submit one or more items with their details and clear photos. Submissions undergo admin approval before appearing on the campus feed.</p>
            </div>

            <?php if (!empty($message)): ?>
                <div class="alert-box <?php echo $message_type === 'success' ? 'alert-success' : 'alert-error'; ?>">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <form class="report-form" method="POST" action="" enctype="multipart/form-data">
                <!-- Dynamic container for single or multiple item blocks -->
                <div class="items-stack" id="itemsStack">
                    <div class="item-entry-card" data-item-index="0">
                        <div class="item-entry-header">
                            <span class="item-entry-badge">Item #1</span>
                            <button type="button" class="btn-remove-item" onclick="removeItemBlock(this)" style="display: none;">Remove</button>
                        </div>

                        <!-- Report status and item name fields -->
                        <div class="form-row">
                            <div class="form-group">
                                <label>Report Status</label>
                                <select name="status[]" class="status-field" onchange="checkExistingMatches(this)" required>
                                    <option value="Lost">Lost Item (Missing Belonging)</option>
                                    <option value="Found">Found Item (Recovered Belonging)</option>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Item Identification</label>
                                <input 
                                    type="text" 
                                    name="item_name[]" 
                                    class="item-name-field"
                                    placeholder="e.g. Phone, Wallet, Tumbler..." 
                                    oninput="checkExistingMatches(this)"
                                    required>
                            </div>
                        </div>

                        <div class="match-hint-box"></div>

                        <!-- Campus building and room/floor fields -->
                        <div class="form-row">
                            <div class="form-group">
                                <label>Antipolo Campus Building</label>
                                <select name="building[]" class="building-field" onchange="toggleCustomBuilding(this)" required>
                                    <option value="" disabled selected>Select Building / Area</option>
                                    <option value="Vicente M. Santos Bldg (VMS)">Vicente M. Santos Bldg (VMS)</option>
                                    <option value="Juliet Santos Bldg (JSB)">Juliet Santos Bldg (JSB)</option>
                                    <option value="St. John the Baptist Hall (SJBH)">St. John the Baptist Hall (SJBH)</option>
                                    <option value="St. Catherine Hall (SCH)">St. Catherine Hall (SCH)</option>
                                    <option value="San Pedro Calungsod Bldg (SPCB)">San Pedro Calungsod Bldg (SPCB)</option>
                                    <option value="Athletics & Gym Center">Athletics & Gym Center</option>
                                    <option value="University Canteen">University Canteen / Food Court</option>
                                    <option value="Main Gate Guard House">Main Gate Guard House</option>
                                    <option value="Others">Others (Please specify)</option>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Specific Room / Floor</label>
                                <input 
                                    type="text" 
                                    name="location_detail[]" 
                                    class="location-detail-field"
                                    placeholder="e.g. 3rd Floor Hallway, Room 304..." 
                                    required>
                            </div>
                        </div>

                        <!-- Custom building field when Others is selected -->
                        <div class="form-group custom-building-group" style="display: none;">
                            <label>Specify Campus Area / Location</label>
                            <input 
                                type="text" 
                                name="custom_building[]" 
                                class="custom-building-field"
                                placeholder="e.g. Student Pavilion, Parking Lot, Oval...">
                        </div>

                        <!-- Image upload dropzone and preview card with change photo action -->
                        <div class="form-group">
                            <label>Photographic Evidence</label>
                            <div class="file-dropzone">
                                <input 
                                    type="file" 
                                    name="item_image[]" 
                                    class="item-image-field"
                                    accept="image/png, image/jpeg, image/jpg, image/webp" 
                                    onchange="previewFilename(this)" 
                                    required>
                                <div class="dropzone-icon">📷</div>
                                <div class="dropzone-text">Tap to select photo or drag image here</div>
                                <div class="dropzone-sub">Supported formats: JPG, PNG, WEBP (Max: 5MB • Actual item photo only)</div>
                            </div>

                            <div class="image-preview-wrap">
                                <img src="" alt="Selected item preview">
                                <div class="preview-footer">
                                    <div class="file-selected-name"></div>
                                    <button type="button" class="btn-change-photo" onclick="triggerChangePhoto(this)">🔄 Change Photo</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Add another item button (shown only after an image is attached) -->
                <button type="button" class="btn-add-item" id="addAnotherItemBtn" onclick="addItemBlock()">+ Add Another Item</button>

                <?php if ($duplicate_warning_required): ?>
                    <label class="confirm-dup-box">
                        <input type="checkbox" name="confirm_duplicate" value="1" required>
                        <span>I checked the feed and confirm these are separate/new reports rather than items already listed.</span>
                    </label>
                <?php endif; ?>

                <!-- Form submit button -->
                <button type="submit" class="btn-submit" id="submitReportBtn">Submit for Admin Approval</button>
            </form>
        </section>
    </main>

    <!-- Page footer -->
    <footer class="page-footer">
        Our Lady of Fatima University &bull; Antipolo Campus Security & Lost and Found Desk
    </footer>

    <script>
        // Duplicate match hint helper
        const existingItems = <?php echo json_encode($existing_items_hint, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const maxFileBytes = 5 * 1024 * 1024;

        function checkExistingMatches(el) {
            const card = el ? el.closest('.item-entry-card') : null;
            if (!card) return;

            const hintBox = card.querySelector('.match-hint-box');
            const nameInput = card.querySelector('.item-name-field');
            const statusSelect = card.querySelector('.status-field');

            const titleVal = (nameInput ? nameInput.value : '').trim().toLowerCase().replace(/\s+/g, ' ');
            const statusVal = ((statusSelect ? statusSelect.value : 'Lost').toUpperCase() === 'FOUND') ? 'FOUND' : 'LOST';

            if (!hintBox) return;

            if (titleVal.length < 2 || !Array.isArray(existingItems)) {
                hintBox.classList.remove('visible');
                hintBox.innerHTML = '';
                return;
            }

            const matches = existingItems.filter(item => {
                const exName = (item.item_name || '').trim().toLowerCase().replace(/\s+/g, ' ');
                return exName && (exName === titleVal || exName.includes(titleVal) || titleVal.includes(exName));
            });

            if (matches.length > 0) {
                const top = matches[0];
                const sameTypeNote = (top.report_type === statusVal)
                    ? ' A similar ' + top.report_type + ' report already exists.'
                    : ' An item with a similar name is already in the registry (' + top.report_type + ').';
                hintBox.innerHTML = '⚠️ <strong>Possible Existing Entry:</strong> "' + escapeHtml(top.item_name) + '" at <strong>' + escapeHtml(top.location) + '</strong>.' + sameTypeNote + ' You may want to check the <a href="index.php#itemsContainer" style="color: #78350f; font-weight: 700; text-decoration: underline;">Home Feed</a> first.';
                hintBox.classList.add('visible');
            } else {
                hintBox.classList.remove('visible');
                hintBox.innerHTML = '';
            }
        }

        function escapeHtml(str) {
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        // Show or hide Add Another Item button based on image selection
        function updateAddItemButtonVisibility() {
            const addBtn = document.getElementById('addAnotherItemBtn');
            const stack = document.getElementById('itemsStack');
            if (!addBtn || !stack) return;

            const cards = stack.querySelectorAll('.item-entry-card');
            const lastCard = cards.length > 0 ? cards[cards.length - 1] : null;
            const lastInput = lastCard ? lastCard.querySelector('.item-image-field') : null;
            const hasImage = !!(lastInput && lastInput.files && lastInput.files.length > 0);

            addBtn.classList.toggle('visible', hasImage);
        }

        // Open file picker when clicking Change Photo button
        function triggerChangePhoto(btn) {
            const card = btn ? btn.closest('.item-entry-card') : null;
            const fileInput = card ? card.querySelector('.item-image-field') : null;
            if (fileInput) {
                fileInput.click();
            }
        }

        // File size check, live image preview, and dropzone swap
        function previewFilename(input) {
            const card = input.closest('.item-entry-card');
            const dropzone = card ? card.querySelector('.file-dropzone') : null;
            const display = card ? card.querySelector('.file-selected-name') : null;
            const previewWrap = card ? card.querySelector('.image-preview-wrap') : null;
            const previewImg = previewWrap ? previewWrap.querySelector('img') : null;

            if (input.files && input.files.length > 0) {
                const file = input.files[0];
                if (file.size > maxFileBytes) {
                    if (display) {
                        display.style.color = '#b91c1c';
                        display.innerText = 'File exceeds 5MB limit (' + file.name + '). Please choose a smaller image.';
                    }
                    input.value = '';
                    if (dropzone) dropzone.classList.remove('has-image');
                    if (previewImg) previewImg.src = '';
                    if (previewWrap) previewWrap.classList.remove('visible');
                    updateAddItemButtonVisibility();
                    return;
                }

                if (display) {
                    display.style.color = 'var(--olfu-green)';
                    display.innerText = 'Selected file: ' + file.name;
                }

                const reader = new FileReader();
                reader.onload = function(e) {
                    if (previewImg) previewImg.src = e.target.result;
                    if (previewWrap) previewWrap.classList.add('visible');
                    if (dropzone) dropzone.classList.add('has-image');
                };
                reader.readAsDataURL(file);
            } else {
                if (display) {
                    display.style.color = 'var(--olfu-green)';
                    display.innerText = '';
                }
                if (dropzone) dropzone.classList.remove('has-image');
                if (previewImg) previewImg.src = '';
                if (previewWrap) previewWrap.classList.remove('visible');
            }

            updateAddItemButtonVisibility();
        }

        // Drag-and-drop visual state and file assignment for dropzones
        function bindDropzoneDragEvents(card) {
            const dropzone = card ? card.querySelector('.file-dropzone') : null;
            const fileInput = card ? card.querySelector('.item-image-field') : null;
            if (!dropzone || !fileInput) return;

            ['dragenter', 'dragover'].forEach(evtName => {
                dropzone.addEventListener(evtName, function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.add('dragover');
                });
            });

            ['dragleave', 'drop'].forEach(evtName => {
                dropzone.addEventListener(evtName, function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.remove('dragover');
                });
            });

            dropzone.addEventListener('drop', function(e) {
                const dt = e.dataTransfer;
                if (dt && dt.files && dt.files.length > 0) {
                    fileInput.files = dt.files;
                    previewFilename(fileInput);
                }
            });
        }

        // Custom building input toggle per item card
        function toggleCustomBuilding(selectEl) {
            const card = selectEl.closest('.item-entry-card');
            const customGroup = card ? card.querySelector('.custom-building-group') : null;
            const customInput = card ? card.querySelector('.custom-building-field') : null;
            if (!customGroup || !customInput) return;

            if (selectEl.value === 'Others') {
                customGroup.style.display = 'flex';
                customInput.required = true;
                customInput.focus();
            } else {
                customGroup.style.display = 'none';
                customInput.required = false;
                customInput.value = '';
            }
        }

        // Add and remove item blocks for multi-item reporting
        function refreshItemLabels() {
            const stack = document.getElementById('itemsStack');
            const submitBtn = document.getElementById('submitReportBtn');
            if (!stack) return;

            const cards = stack.querySelectorAll('.item-entry-card');
            cards.forEach((card, idx) => {
                const badge = card.querySelector('.item-entry-badge');
                const removeBtn = card.querySelector('.btn-remove-item');
                if (badge) badge.textContent = 'Item #' + (idx + 1);
                if (removeBtn) removeBtn.style.display = (cards.length > 1) ? 'inline-block' : 'none';
            });

            if (submitBtn) {
                submitBtn.textContent = (cards.length > 1)
                    ? ('Submit ' + cards.length + ' Items for Admin Approval')
                    : 'Submit for Admin Approval';
            }

            updateAddItemButtonVisibility();
        }

        function addItemBlock() {
            const stack = document.getElementById('itemsStack');
            if (!stack) return;

            const firstCard = stack.querySelector('.item-entry-card');
            if (!firstCard) return;

            const clone = firstCard.cloneNode(true);

            const statusSelect = clone.querySelector('.status-field');
            if (statusSelect) statusSelect.selectedIndex = 0;

            const nameInput = clone.querySelector('.item-name-field');
            if (nameInput) nameInput.value = '';

            const buildingSelect = clone.querySelector('.building-field');
            if (buildingSelect) buildingSelect.selectedIndex = 0;

            const detailInput = clone.querySelector('.location-detail-field');
            if (detailInput) detailInput.value = '';

            const customGroup = clone.querySelector('.custom-building-group');
            const customInput = clone.querySelector('.custom-building-field');
            if (customGroup) customGroup.style.display = 'none';
            if (customInput) {
                customInput.required = false;
                customInput.value = '';
            }

            const hintBox = clone.querySelector('.match-hint-box');
            if (hintBox) {
                hintBox.classList.remove('visible');
                hintBox.innerHTML = '';
            }

            const dropzone = clone.querySelector('.file-dropzone');
            if (dropzone) dropzone.classList.remove('dragover', 'has-image');

            const fileInput = clone.querySelector('.item-image-field');
            if (fileInput) fileInput.value = '';

            const fileDisplay = clone.querySelector('.file-selected-name');
            if (fileDisplay) fileDisplay.innerText = '';

            const previewWrap = clone.querySelector('.image-preview-wrap');
            const previewImg = previewWrap ? previewWrap.querySelector('img') : null;
            if (previewWrap) previewWrap.classList.remove('visible');
            if (previewImg) previewImg.src = '';

            stack.appendChild(clone);
            bindDropzoneDragEvents(clone);
            refreshItemLabels();
        }

        function removeItemBlock(btn) {
            const stack = document.getElementById('itemsStack');
            const card = btn ? btn.closest('.item-entry-card') : null;
            if (!stack || !card) return;

            if (stack.querySelectorAll('.item-entry-card').length > 1) {
                card.remove();
                refreshItemLabels();
            }
        }

        // Initialize drag-and-drop listeners on initial item card
        document.querySelectorAll('#itemsStack .item-entry-card').forEach(bindDropzoneDragEvents);
        updateAddItemButtonVisibility();
    </script>
</body>
</html>