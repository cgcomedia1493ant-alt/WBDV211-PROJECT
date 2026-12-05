<?php
date_default_timezone_set('Asia/Manila');
session_start();

// Ensure either student/staff OR custodian admin is authenticated
$is_authenticated = isset($_SESSION['user_id']) || isset($_SESSION['user_email']) || !empty($_SESSION['admin_logged_in']);

if (!$is_authenticated) {
    header("Location: backend/login/login.php");
    exit();
}

require_once __DIR__ . '/backend/mailer.php';

$data_file = __DIR__ . '/backend/admin/item_data.json';
$items_data = file_exists($data_file) ? (json_decode(file_get_contents($data_file), true) ?: []) : [];

// Build lightweight list of existing items for duplicate/match hints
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

// Handle item report submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw_status   = trim($_POST['status'] ?? 'Lost');
    $report_type  = (strtoupper($raw_status) === 'FOUND') ? 'FOUND' : 'LOST';
    $item_title   = trim($_POST['item_name'] ?? '');
    $raw_building = trim($_POST['building'] ?? '');
    $confirm_dup  = !empty($_POST['confirm_duplicate']);

    // Check if custom building was provided via 'Others'
    if ($raw_building === 'Others') {
        $building = trim($_POST['custom_building'] ?? '');
    } else {
        $building = $raw_building;
    }

    $location_detail = trim($_POST['location_detail'] ?? '');
    $full_location = !empty($location_detail) ? ($building . ' (' . $location_detail . ')') : $building;

    $max_file_bytes = 5 * 1024 * 1024; // 5MB

    // Check if an entry with the same item name and report type already exists
    $norm_title = strtolower(preg_replace('/\s+/', ' ', $item_title));
    $matched_existing = null;
    if ($norm_title !== '') {
        foreach ($existing_items_hint as $ex) {
            $ex_norm = strtolower(preg_replace('/\s+/', ' ', trim($ex['item_name'])));
            if ($ex_norm !== '' && $ex_norm === $norm_title && $ex['report_type'] === $report_type) {
                $matched_existing = $ex;
                break;
            }
        }
    }

    if (empty($item_title) || empty($building)) {
        $message = 'Please provide the item name and designated campus building or area.';
        $message_type = 'error';
    } elseif (!isset($_FILES['item_image']) || $_FILES['item_image']['error'] !== UPLOAD_ERR_OK) {
        $message = 'Please attach a clear photo of the item for verification.';
        $message_type = 'error';
    } elseif ($_FILES['item_image']['size'] > $max_file_bytes) {
        $message = 'Image file is too large. Maximum allowed size is 5MB.';
        $message_type = 'error';
    } elseif ($matched_existing !== null && !$confirm_dup) {
        $duplicate_warning_required = true;
        $message = 'A "' . htmlspecialchars($matched_existing['item_name'], ENT_QUOTES, 'UTF-8') . '" (' . $matched_existing['report_type'] . ') is already logged near ' . htmlspecialchars($matched_existing['location'], ENT_QUOTES, 'UTF-8') . '. Please check if it matches or tick the confirmation box below to publish as a separate report.';
        $message_type = 'error';
    } else {
        $upload_dir = 'uploads/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }

        $file_tmp  = $_FILES['item_image']['tmp_name'];
        $file_name = preg_replace('/[^a-zA-Z0-9_\.-]/', '_', basename($_FILES['item_image']['name']));
        $file_ext  = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

        // Allowed formats without GIF + verify actual image content
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp'];
        $img_info = @getimagesize($file_tmp);

        if (!in_array($file_ext, $allowed_exts) || $img_info === false) {
            $message = 'Please upload a valid image file (JPG, PNG, or WEBP).';
            $message_type = 'error';
        } else {
            // Standardize saved name with timestamp prefix
            $clean_title  = preg_replace('/[^a-zA-Z0-9_-]/', '', str_replace(' ', '_', $item_title));
            $new_filename = time() . '_' . $clean_title . '.' . $file_ext;
            $destination  = $upload_dir . $new_filename;

            if (move_uploaded_file($file_tmp, $destination)) {
                $reporter_id    = $_SESSION['user_id'] ?? null;
                $reporter_email = trim((string) ($_SESSION['user_email'] ?? ''));
                $reporter_name  = trim((string) ($_SESSION['user_name'] ?? (!empty($_SESSION['admin_logged_in']) ? 'Custodian' : 'Student')));

                $items_data[$new_filename] = [
                    'item_name'       => $item_title,
                    'status'          => 'PENDING APPROVAL',
                    'approval_status' => 'pending',
                    'report_type'     => $report_type,
                    'location'        => $full_location,
                    'user_id'         => $reporter_id,
                    'reporter_email'  => $reporter_email,
                    'reporter_name'   => $reporter_name,
                    'submitted_at'    => date('c')
                ];
                file_put_contents($data_file, json_encode($items_data, JSON_PRETTY_PRINT));

                if (!isset($_SESSION['my_reported_files']) || !is_array($_SESSION['my_reported_files'])) {
                    $_SESSION['my_reported_files'] = [];
                }
                if (!in_array($new_filename, $_SESSION['my_reported_files'], true)) {
                    $_SESSION['my_reported_files'][] = $new_filename;
                }

                // Send confirmation email to the reporter via PHPMailer
                $student_mail_sent = false;
                if ($reporter_email !== '' && filter_var($reporter_email, FILTER_VALIDATE_EMAIL)) {
                    $student_mail_sent = sendReportPendingEmail(
                        $reporter_email,
                        $reporter_name,
                        $item_title,
                        $report_type,
                        $full_location
                    );
                }

                if ($student_mail_sent) {
                    $message = 'Report submitted! A confirmation email has been sent to your inbox. Your item is for checking and waiting to be approved before going to the live feed.';
                } else {
                    $message = 'Report submitted! Your item is now for checking and waiting to be approved before appearing on the live feed.';
                }
                $message_type = 'success';
            } else {
                $message = 'File upload failed. Please verify folder permissions.';
                $message_type = 'error';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Report Item - OLFU Lost & Found Portal</title>
    <style>
        :root {
            --olfu-green: #005a36;
            --olfu-hover: #004428;
            --olfu-gold: #f4c430;
            --olfu-light: #e8f5e9;
            --bg: #f8fafc;
            --card-bg: #ffffff;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --border-color: #cbd5e1;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }

        html, body {
            overflow-x: hidden;
            width: 100%;
            background-color: var(--bg);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        .navbar {
            background: linear-gradient(135deg, rgba(0, 90, 54, 0.96) 0%, rgba(0, 68, 40, 0.98) 100%);
            padding: 0.75rem 0;
            box-shadow: 0 4px 15px rgba(0,0,0,0.12);
            width: 100%;
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .nav-container {
            max-width: 1040px;
            margin: auto;
            padding: 0 0.85rem;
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
            padding: 0.45rem 0.8rem;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.15);
            border: 1px solid rgba(255, 255, 255, 0.3);
            transition: all 0.2s ease;
            white-space: nowrap;
            flex-shrink: 0;
        }

        .btn-back:hover {
            background: rgba(255, 255, 255, 0.25);
            transform: translateY(-1px);
        }

        .page-container {
            max-width: 780px;
            width: 100%;
            margin: 1.8rem auto;
            padding: 0 1rem;
            flex-grow: 1;
        }

        .form-card {
            background: #ffffff;
            border-radius: 18px;
            padding: 2rem 1.5rem;
            box-shadow: 0 12px 35px rgba(0, 90, 54, 0.08);
            border: 1px solid #e2e8f0;
            position: relative;
            width: 100%;
        }

        .form-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, var(--olfu-green), var(--olfu-gold));
            border-radius: 18px 18px 0 0;
        }

        .form-header {
            margin-bottom: 1.5rem;
        }

        .form-header h1 {
            color: var(--olfu-green);
            font-size: 1.45rem;
            font-weight: 800;
            margin-bottom: 0.3rem;
        }

        .form-header p {
            color: var(--text-muted);
            font-size: 0.88rem;
            line-height: 1.5;
        }

        .alert-box {
            padding: 0.85rem 1.1rem;
            border-radius: 10px;
            font-size: 0.88rem;
            font-weight: 600;
            margin-bottom: 1.5rem;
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

        .match-hint-box {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #92400e;
            padding: 0.7rem 0.9rem;
            border-radius: 10px;
            font-size: 0.8rem;
            line-height: 1.45;
            display: none;
        }

        .match-hint-box.visible {
            display: block;
        }

        .confirm-dup-box {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 0.75rem 0.9rem;
            border-radius: 10px;
            font-size: 0.82rem;
            font-weight: 600;
            display: flex;
            align-items: flex-start;
            gap: 0.55rem;
        }

        .confirm-dup-box input[type="checkbox"] {
            width: auto;
            margin-top: 2px;
            cursor: pointer;
        }

        .report-form {
            display: flex;
            flex-direction: column;
            gap: 1.2rem;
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
            font-size: 0.78rem;
            font-weight: 700;
            color: #334155;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .form-group input,
        .form-group select {
            padding: 0.75rem 0.9rem;
            border: 1.5px solid var(--border-color);
            border-radius: 10px;
            font-size: 0.88rem;
            color: var(--text-main);
            outline: none;
            background: #ffffff;
            transition: all 0.2s ease;
            width: 100%;
        }

        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--olfu-green);
            box-shadow: 0 0 0 3.5px rgba(0, 90, 54, 0.1);
        }

        .file-dropzone {
            border: 2px dashed #cbd5e1;
            border-radius: 12px;
            padding: 1.5rem 1.2rem;
            text-align: center;
            background: #f8fafc;
            cursor: pointer;
            transition: all 0.2s ease;
            position: relative;
        }

        .file-dropzone:hover {
            border-color: var(--olfu-green);
            background: var(--olfu-light);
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
            margin-bottom: 0.3rem;
        }

        .dropzone-text {
            font-size: 0.85rem;
            font-weight: 700;
            color: var(--text-main);
        }

        .dropzone-sub {
            font-size: 0.75rem;
            color: var(--text-muted);
            margin-top: 4px;
        }

        .file-selected-name {
            margin-top: 0.6rem;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--olfu-green);
        }

        .btn-submit {
            background: linear-gradient(135deg, var(--olfu-green) 0%, var(--olfu-hover) 100%);
            color: #ffffff;
            padding: 0.9rem;
            border: none;
            border-radius: 10px;
            font-size: 0.95rem;
            font-weight: 800;
            letter-spacing: 0.4px;
            cursor: pointer;
            margin-top: 0.4rem;
            box-shadow: 0 6px 18px rgba(0, 90, 54, 0.25);
            transition: all 0.2s ease;
            width: 100%;
        }

        .btn-submit:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 22px rgba(0, 90, 54, 0.35);
        }

        .page-footer {
            background: #ffffff;
            padding: 1.25rem 1rem;
            text-align: center;
            font-size: 0.78rem;
            color: var(--text-muted);
            border-top: 1px solid #e2e8f0;
            margin-top: auto;
            width: 100%;
        }

        @media screen and (max-width: 640px) {
            .form-row {
                grid-template-columns: 1fr;
            }

            .form-card {
                padding: 1.5rem 1.1rem;
            }

            .brand-title {
                font-size: 1rem;
            }

            .brand-campus {
                font-size: 0.68rem;
            }

            .btn-back {
                font-size: 0.75rem;
                padding: 0.4rem 0.6rem;
            }
        }
    </style>
</head>
<body>

    <!-- Header Bar -->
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

    <!-- Main Content Form -->
    <main class="page-container">
        <section class="form-card">
            <div class="form-header">
                <h1>Report a Belonging</h1>
                <p>Submit item details and a clear photo of the actual item. Submissions undergo admin approval before appearing on the campus feed.</p>
            </div>

            <?php if (!empty($message)): ?>
                <div class="alert-box <?php echo $message_type === 'success' ? 'alert-success' : 'alert-error'; ?>">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <form class="report-form" method="POST" action="" enctype="multipart/form-data">
                <!-- Status & Title Row -->
                <div class="form-row">
                    <div class="form-group">
                        <label for="status">Report Status</label>
                        <select id="status" name="status" onchange="checkExistingMatches()" required>
                            <option value="Lost">Lost Item (Missing Belonging)</option>
                            <option value="Found">Found Item (Recovered Belonging)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="item_name">Item Identification</label>
                        <input 
                            type="text" 
                            id="item_name" 
                            name="item_name" 
                            placeholder="e.g. Phone, Wallet, Tumbler..." 
                            oninput="checkExistingMatches()"
                            required>
                    </div>
                </div>

                <div id="existingMatchHint" class="match-hint-box"></div>

                <!-- Building & Spot Location Row -->
                <div class="form-row">
                    <div class="form-group">
                        <label for="building">Antipolo Campus Building</label>
                        <select id="building" name="building" onchange="toggleCustomBuilding(this.value)" required>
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
                        <label for="location_detail">Specific Room / Floor</label>
                        <input 
                            type="text" 
                            id="location_detail" 
                            name="location_detail" 
                            placeholder="e.g. 3rd Floor Hallway, Room 304..." 
                            required>
                    </div>
                </div>

                <!-- Custom Building Input (Appears only when "Others" is selected) -->
                <div class="form-group" id="customBuildingGroup" style="display: none;">
                    <label for="custom_building">Specify Campus Area / Location</label>
                    <input 
                        type="text" 
                        id="custom_building" 
                        name="custom_building" 
                        placeholder="e.g. Student Pavilion, Parking Lot, Oval...">
                </div>

                <!-- File Dropzone (GIF format removed) -->
                <div class="form-group">
                    <label>Photographic Evidence</label>
                    <div class="file-dropzone">
                        <input 
                            type="file" 
                            id="item_image" 
                            name="item_image" 
                            accept="image/png, image/jpeg, image/jpg, image/webp" 
                            onchange="previewFilename(this)" 
                            required>
                        <div class="dropzone-icon">📷</div>
                        <div class="dropzone-text">Click to browse or drag image here</div>
                        <div class="dropzone-sub">Supported formats: JPG, PNG, WEBP (Max: 5MB • Actual item photo only)</div>
                        <div id="fileDisplay" class="file-selected-name"></div>
                    </div>
                </div>

                <?php if ($duplicate_warning_required): ?>
                    <label class="confirm-dup-box">
                        <input type="checkbox" name="confirm_duplicate" value="1" required>
                        <span>I checked the feed and confirm this is a separate/new report rather than an item already listed.</span>
                    </label>
                <?php endif; ?>

                <!-- Submit Button -->
                <button type="submit" class="btn-submit">Submit for Admin Approval</button>
            </form>
        </section>
    </main>

    <footer class="page-footer">
        Our Lady of Fatima University &bull; Antipolo Campus Security & Lost and Found Desk
    </footer>

    <script>
        const existingItems = <?php echo json_encode($existing_items_hint, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const maxFileBytes = 5 * 1024 * 1024;

        function checkExistingMatches() {
            const hintBox = document.getElementById('existingMatchHint');
            const titleVal = (document.getElementById('item_name').value || '').trim().toLowerCase().replace(/\s+/g, ' ');
            const statusVal = ((document.getElementById('status').value || 'Lost').toUpperCase() === 'FOUND') ? 'FOUND' : 'LOST';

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

        function previewFilename(input) {
            const display = document.getElementById('fileDisplay');
            if (input.files && input.files.length > 0) {
                const file = input.files[0];
                if (file.size > maxFileBytes) {
                    display.style.color = '#b91c1c';
                    display.innerText = 'File exceeds 5MB limit (' + file.name + '). Please choose a smaller image.';
                    input.value = '';
                    return;
                }
                display.style.color = 'var(--olfu-green)';
                display.innerText = 'Selected file: ' + file.name;
            } else {
                display.style.color = 'var(--olfu-green)';
                display.innerText = '';
            }
        }

        function toggleCustomBuilding(val) {
            const customGroup = document.getElementById('customBuildingGroup');
            const customInput = document.getElementById('custom_building');
            if (val === 'Others') {
                customGroup.style.display = 'flex';
                customInput.required = true;
                customInput.focus();
            } else {
                customGroup.style.display = 'none';
                customInput.required = false;
                customInput.value = '';
            }
        }
    </script>
</body>
</html>