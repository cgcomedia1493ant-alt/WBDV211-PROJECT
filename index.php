<?php
/**
 * OLFU Antipolo Lost & Found Portal - Main Landing Page
 * This file handles user sessions, authentication status verification, 
 * renders the responsive UI, and displays the real-time campus belongings feed.
 */

// Start user session to verify authentication status
session_start();

// Determine whether student/staff or custodian admin is authenticated
$is_admin = !empty($_SESSION['admin_logged_in']);
$is_student = isset($_SESSION['user_id']) || isset($_SESSION['user_email']);
$is_logged_in = $is_admin || $is_student;

// Generate user display name and initials for the top navigation greeting chip
if ($is_admin) {
    $user_display = 'Custodian';
    $first_name = 'Custodian';
    $user_initials = 'CA';
} elseif ($is_student) {
    $user_display = $_SESSION['user_name'] ?? 'Student';
    $name_parts = array_values(array_filter(explode(' ', trim($user_display))));
    $first_name = $name_parts[0] ?? 'Student';
    
    // Generate two-letter initials (First Name Initial + Last Name Initial)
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OLFU Antipolo - Lost & Found Portal</title>

    <style>
        /* ==========================================================================
           1. ROOT VARIABLES & GLOBAL RESET
           ========================================================================== */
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
        }

        html, body {
            overflow-x: hidden;
            width: 100%;
            background-color: var(--bg);
            color: var(--text-primary);
            min-height: 100vh;
        }

        /* ==========================================================================
           2. GLASSMORPHISM STYLES
           ========================================================================== */
        .glass-panel {
            background: rgba(255, 255, 255, 0.92) !important;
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

        /* ==========================================================================
           3. FIXED TOP NAVBAR & BRANDING
           ========================================================================== */
        .navbar {
            background: linear-gradient(135deg, rgba(1, 88, 25, 0.98) 0%, rgba(4, 109, 9, 0.99) 100%);
            padding: 0.85rem 0;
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
        }

        .brand-link {
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
        }

        .logo-circle {
            width: 48px;
            height: 48px;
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
            width: 38px;
            height: 38px;
            object-fit: contain;
            transition: all 0.2s ease;
        }

        .brand-text-group {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .brand-stacked {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .brand-line-top {
            font-family: "Times New Roman", Times, Georgia, serif;
            font-size: 1.06rem;
            font-weight: 500;
            letter-spacing: 1.2px;
            color: #ffffff;
            line-height: 1.0;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .brand-line-bottom {
            font-family: "Times New Roman", Times, Georgia, serif;
            font-size: 1.06rem;
            font-weight: 700;
            letter-spacing: 3.0px;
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

        .nav-right {
            display: flex;
            align-items: center;
            gap: 0.85rem;
            flex-shrink: 0;
            position: relative;
        }

        .user-menu-wrapper {
            position: relative;
        }

        .user-greeting-chip {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.3);
            padding: 5px 14px 5px 6px;
            border-radius: 20px;
            color: #ffffff;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .user-greeting-chip:hover {
            background: rgba(255, 255, 255, 0.25);
            border-color: var(--olfu-gold);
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
        }

        .user-name-title {
            font-size: 0.88rem;
            font-weight: 700;
            color: #ffffff;
            white-space: nowrap;
            letter-spacing: 0.2px;
        }

        .user-chevron {
            font-size: 0.7rem;
            opacity: 0.85;
            transition: transform 0.2s ease;
        }

        .user-greeting-chip.open .user-chevron {
            transform: rotate(180deg);
        }

        .user-dropdown-menu {
            position: absolute;
            top: calc(100% + 8px);
            right: 0;
            min-width: 205px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.16);
            padding: 0.45rem;
            display: none;
            flex-direction: column;
            gap: 0.2rem;
            z-index: 1500;
        }

        .user-dropdown-menu.active {
            display: flex;
        }

        .user-dropdown-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 0.6rem 0.75rem;
            border-radius: 8px;
            text-decoration: none;
            font-size: 0.84rem;
            font-weight: 600;
            color: var(--text-primary);
            transition: background 0.15s ease, color 0.15s ease;
        }

        .user-dropdown-item:hover {
            background: var(--olfu-light);
            color: var(--olfu-green);
        }

        .user-dropdown-item.logout-item {
            color: #b91c1c;
        }

        .user-dropdown-item.logout-item:hover {
            background: #fef2f2;
            color: #991b1b;
        }

        .nav-link-login {
            color: #ffffff;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.88rem;
            padding: 0.4rem 0.75rem;
            background: rgba(255, 255, 255, 0.15);
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 8px;
            transition: all 0.2s ease;
        }

        .nav-link-login:hover {
            background: rgba(255, 255, 255, 0.25);
        }

        @media screen and (min-width: 992px) {
            .navbar { padding: 1.1rem 0; }
            .logo-circle { width: 56px; height: 56px; border-width: 2.5px; }
            .brand-logo { width: 44px; height: 44px; }
            .burger-btn { padding: 8px 10px; }
        }

        /* ==========================================================================
           4. BURGER BUTTON & CLEAN SIDEBAR DRAWER
           ========================================================================== */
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
            width: 20px;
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
        }

        .sidebar-overlay.active { display: block; }

        .sidebar-drawer {
            position: fixed;
            top: 0;
            right: -320px;
            width: 290px;
            max-width: 85vw;
            height: 100vh;
            background: rgba(255, 255, 255, 0.98);
            backdrop-filter: blur(16px);
            box-shadow: -6px 0 25px rgba(0, 0, 0, 0.15);
            z-index: 2001;
            display: flex;
            flex-direction: column;
            transition: right 0.35s ease;
            padding: 1.5rem 1.25rem;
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
            padding: 0.75rem 0.95rem;
            text-decoration: none;
            color: var(--text-primary);
            font-weight: 600;
            font-size: 0.9rem;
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
        }

        .sidebar-admin-link:hover {
            background: var(--olfu-green) !important;
            color: #ffffff !important;
        }

        /* ==========================================================================
           5. HERO BANNER SECTION
           ========================================================================== */
        .hero-section {
            background: linear-gradient(135deg, rgba(1, 78, 24, 0.86) 0%, rgba(0, 90, 54, 0.88) 100%),
                        url('frontend/assets/images/OLFU Front.png') center / cover no-repeat;
            color: #ffffff;
            padding: 9rem 1rem 5.2rem;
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
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 0.8px;
            margin-bottom: 0.8rem;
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
            margin-bottom: 1.5rem;
            line-height: 1.5;
            max-width: 580px;
            margin-left: auto;
            margin-right: auto;
            padding: 0 0.5rem;
            text-shadow: 0 1px 4px rgba(0,0,0,0.32);
        }

        .hero-actions {
            display: flex;
            justify-content: center;
            gap: 0.75rem;
            flex-wrap: wrap;
        }

        .btn-hero-primary {
            background: var(--olfu-gold);
            color: #004428;
            padding: 0.72rem 1.45rem;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 800;
            font-size: 0.88rem;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.16);
            transition: transform 0.2s;
            display: inline-block;
        }

        .btn-hero-primary:hover { transform: translateY(-2px); }

        .btn-hero-secondary {
            background: rgba(255, 255, 255, 0.14);
            color: #ffffff;
            border: 1.5px solid rgba(255, 255, 255, 0.42);
            padding: 0.72rem 1.45rem;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.88rem;
            backdrop-filter: blur(4px);
            display: inline-block;
            transition: background 0.2s;
        }

        .btn-hero-secondary:hover {
            background: rgba(255, 255, 255, 0.22);
        }

        .process-cards-section {
            max-width: 1140px;
            margin: -1.6rem auto 2rem;
            padding: 0 1rem;
            position: relative;
            z-index: 10;
        }

        .process-cards-wrapper {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
            width: 100%;
        }

        /* ==========================================================================
           6. FEED CONTAINER, SEARCH/STATUS CONTROLS & ITEM CARDS GRID
           ========================================================================== */
        .container {
            max-width: 1140px;
            margin: 1.25rem auto 1.5rem;
            padding: 0 1rem;
        }

        .filter-card {
            padding: 1.35rem 1.5rem;
            border-radius: 14px;
            border-left: 4px solid var(--olfu-green) !important;
            margin-bottom: 1.5rem;
        }

        .filter-card h2 {
            color: var(--olfu-green);
            font-size: 1.32rem;
            font-weight: 800;
        }

        .filter-card p {
            color: var(--text-secondary);
            font-size: 0.88rem;
            margin-top: 4px;
        }

        .feed-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.85rem;
            margin-top: 1rem;
            padding-top: 1rem;
            border-top: 1px solid #e2e8f0;
        }

        .search-input-wrap {
            position: relative;
            flex: 1 1 280px;
            max-width: 440px;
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
            padding: 0.62rem 2.2rem 0.62rem 2.35rem;
            border: 1.5px solid #cbd5e1;
            border-radius: 9px;
            font-size: 0.88rem;
            color: var(--text-primary);
            background: #ffffff;
            outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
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
            font-size: 1rem;
            cursor: pointer;
            display: none;
            line-height: 1;
            padding: 2px 4px;
        }

        .clear-search-btn.visible {
            display: inline-block;
        }

        .status-filter-group {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
        }

        .filter-pill {
            padding: 0.48rem 0.92rem;
            border-radius: 20px;
            border: 1.5px solid #cbd5e1;
            background: #ffffff;
            color: var(--text-primary);
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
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
            gap: 1.25rem !important;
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
            padding: 1.15rem;
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
            flex-grow: 1;
        }

        .card-content h3 {
            font-size: 1.05rem;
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
            margin: 2px 0 8px 0;
        }

        .btn-claim {
            margin-top: auto;
            padding: 0.7rem;
            background: var(--olfu-green);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 0.88rem;
            cursor: pointer;
            transition: background 0.2s ease;
            width: 100%;
        }

        .btn-claim:hover { background: var(--olfu-hover); }

        .btn-claim.claimed-btn {
            background: #475569;
        }

        .btn-claim.claimed-btn:hover {
            background: #334155;
        }

        .no-match-box {
            grid-column: 1 / -1;
            text-align: center;
            padding: 3rem 1.5rem;
            border-radius: 14px;
            border: 2px dashed #cbd5e1;
            display: none;
        }

        .auth-gate-box {
            text-align: center;
            padding: 2.5rem 1.25rem;
            border-radius: 16px;
            border: 2px dashed rgba(0, 90, 54, 0.35);
            max-width: 640px;
            margin: 1.5rem auto;
        }

        .auth-gate-title {
            color: var(--olfu-green);
            font-size: 1.3rem;
            font-weight: 800;
            margin-bottom: 0.5rem;
        }

        .auth-gate-text {
            color: var(--text-secondary);
            font-size: 0.88rem;
            line-height: 1.5;
            margin-bottom: 1.5rem;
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
            padding: 0.75rem 1.5rem;
            border-radius: 8px;
            font-weight: 700;
            text-decoration: none;
            font-size: 0.88rem;
            display: inline-block;
            box-shadow: 0 4px 12px rgba(0, 90, 54, 0.2);
            transition: background 0.2s;
        }

        .btn-auth-login:hover { background: var(--olfu-hover); }

        .btn-auth-register {
            background: #ffffff;
            color: var(--olfu-green);
            border: 2px solid var(--olfu-green);
            padding: 0.75rem 1.5rem;
            border-radius: 8px;
            font-weight: 700;
            text-decoration: none;
            font-size: 0.88rem;
            display: inline-block;
            transition: all 0.2s ease;
        }

        .btn-auth-register:hover { background: var(--olfu-light); }

        /* ==========================================================================
           7. FOOTER STYLES
           ========================================================================== */
        .footer {
            background: #003906;
            color: #cbd5e1;
            padding: 3rem 1rem 1.5rem;
            margin-top: 4rem;
            border-top: 4px solid var(--olfu-gold);
            width: 100%;
        }

        .footer-container {
            max-width: 1140px;
            margin: auto;
            display: grid;
            grid-template-columns: 1.5fr 1fr 1.2fr;
            gap: 2.5rem;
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
            gap: 0.55rem;
        }

        .footer-links a {
            color: #cbd5e1;
            text-decoration: none;
            font-size: 0.85rem;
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
            margin: 2rem auto 0;
            padding-top: 1.2rem;
            border-top: 1px solid rgba(255, 255, 255, 0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.8rem;
            font-size: 0.78rem;
            color: #64748b;
        }

        /* ==========================================================================
           8. MODALS, BLURRED LIGHTBOX & INTERACTIVE CAMPUS MAP STYLES
           ========================================================================== */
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
        }

        .modal-content {
            padding: 1.8rem 1.4rem;
            border-radius: 16px;
            width: 100%;
            max-width: 720px;
            position: relative;
            background: #ffffff;
            box-shadow: 0 20px 45px rgba(0, 0, 0, 0.25);
            max-height: 90vh;
            overflow-y: auto;
        }

        .lightbox-card {
            max-width: 680px;
            padding: 1.5rem;
        }

        .lightbox-img-box {
            width: 100%;
            max-height: 62vh;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            overflow: hidden;
            margin: 0.85rem 0 1rem;
        }

        .lightbox-img-box img {
            max-width: 100%;
            max-height: 58vh;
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
            gap: 0.75rem;
            margin-bottom: 1rem;
        }

        .close-btn {
            position: absolute;
            top: 14px;
            right: 18px;
            font-size: 1.5rem;
            cursor: pointer;
            color: var(--text-secondary);
            transition: color 0.2s;
            background: none;
            border: none;
        }

        .close-btn:hover { color: var(--text-primary); }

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
            height: 360px;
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

        /* ==========================================================================
           9. MOBILE MEDIA QUERIES
           ========================================================================== */
        @media screen and (max-width: 850px) {
            .items-grid { grid-template-columns: repeat(2, 1fr) !important; }
        }

        @media screen and (max-width: 768px) {
            .footer-container { grid-template-columns: 1fr; gap: 1.8rem; }
            .footer-bottom { flex-direction: column; text-align: center; }
        }

        @media screen and (max-width: 650px) {
            .hero-section { padding-top: 5.5rem; }
            .brand-campus, .brand-portal { display: none; }
            .brand-title { font-size: 1.35rem; }
            .logo-circle { width: 42px; height: 42px; }
            .brand-logo { width: 34px; height: 34px; }
            .user-greeting-chip { padding: 4px 10px 4px 5px; }
            .user-avatar-circle { width: 24px; height: 24px; font-size: 0.68rem; }
            .user-name-title { font-size: 0.8rem; }
            .hero-title { font-size: 1.45rem; }
            .hero-subtitle { font-size: 0.85rem; }
            .hero-actions { flex-direction: column; width: 100%; }
            .btn-hero-primary, .btn-hero-secondary { width: 100%; text-align: center; }
            .process-cards-wrapper { grid-template-columns: 1fr; }
            .process-cards-section { margin-top: -1rem; }
            .items-grid { grid-template-columns: 1fr !important; }
        }
    </style>
</head>
<body>

    <!-- TOP NAVIGATION BAR -->
    <header class="navbar">
        <div class="nav-container">
            <a href="index.php" class="brand-link">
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

            <!-- Clean Top Right Actions -->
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
                            <a href="backend/login/forgot_password.php" class="user-dropdown-item" role="menuitem">
                                🔑 Change Password
                            </a>
                            <a href="backend/login/logout.php" class="user-dropdown-item logout-item" role="menuitem">
                                🚪 Log Out Account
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

    <!-- SIDEBAR DRAWER MENU -->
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

    <!-- HERO LANDING BANNER SECTION -->
    <section class="hero-section">
        <div class="hero-content">
            <span class="hero-badge glass-badge">OFFICIAL CAMPUS RECOVERY DESK</span>
            <h1 class="hero-title">Lost or Found Something at OLFU Antipolo?</h1>
            <p class="hero-subtitle">Report misplaced items or claim belongings recovered across campus facilities.</p>
            <div class="hero-actions">
                <a href="<?php echo $is_logged_in ? 'report.php' : 'backend/login/login.php'; ?>" class="btn-hero-primary">Report Item</a>
                <a href="#itemsContainer" class="btn-hero-secondary">Browse Belongings Feed</a>
            </div>
        </div>
    </section>

    <!-- 3-STEP PROCESS CARDS -->
    <section class="process-cards-section">
        <div class="process-cards-wrapper">
            <div class="glass-panel" style="padding: 1.15rem 1.25rem; border-radius: 14px;">
                <div style="font-size: 1.45rem; margin-bottom: 0.35rem;">🔎</div>
                <h3 style="font-size: 0.95rem; color: var(--text-primary); margin-bottom: 0.25rem; font-weight: 700;">1. Search the Feed</h3>
                <p style="font-size: 0.8rem; color: var(--text-secondary); line-height: 1.45;">Check updates with facility location tags across campus grounds.</p>
            </div>
            <div class="glass-panel" style="padding: 1.15rem 1.25rem; border-radius: 14px;">
                <div style="font-size: 1.45rem; margin-bottom: 0.35rem;">📝</div>
                <h3 style="font-size: 0.95rem; color: var(--text-primary); margin-bottom: 0.25rem; font-weight: 700;">2. Submit Claim Proof</h3>
                <p style="font-size: 0.8rem; color: var(--text-secondary); line-height: 1.45;">Use the Claim button to submit identifying proof using your OLFU email.</p>
            </div>
            <div class="glass-panel" style="padding: 1.15rem 1.25rem; border-radius: 14px;">
                <div style="font-size: 1.45rem; margin-bottom: 0.35rem;">🏛️</div>
                <h3 style="font-size: 0.95rem; color: var(--text-primary); margin-bottom: 0.25rem; font-weight: 700;">3. Claim at Guard House</h3>
                <p style="font-size: 0.8rem; color: var(--text-secondary); line-height: 1.45;">Present your valid OLFU Student ID at the Campus Security Desk for handover.</p>
            </div>
        </div>
    </section>

    <!-- MAIN FEED CONTAINER -->
    <main class="container" id="itemsContainer">
        <!-- HEADER / FILTER BANNER -->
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
            <!-- ITEMS GRID FEED (AUTHENTICATED ONLY) -->
            <section class="items-grid" id="itemsGrid">
                <?php
                $data_file = __DIR__ . '/backend/admin/item_data.json';
                $items_data = file_exists($data_file) ? json_decode(file_get_contents($data_file), true) : [];
                $upload_dir = 'uploads/';
                $images = glob($upload_dir . '*.{jpg,jpeg,png,webp}', GLOB_BRACE);

                if (!empty($images)):
                    rsort($images);
                    $sample_buildings = [
                        'Vicente M. Santos Bldg (VMS)',
                        'Juliet Santos Bldg (JSB)',
                        'St. John the Baptist Hall (SJBH)',
                        'St. Catherine Hall (SCH)',
                        'San Pedro Calungsod Bldg (SPCB)',
                        'Athletics & Gym Center',
                    ];

                    foreach ($images as $img_path):
                        $filename     = basename($img_path);
                        $display_name = preg_replace('/^\d+_/', '', pathinfo($filename, PATHINFO_FILENAME));
                        $display_name = ucwords(str_replace('_', ' ', $display_name));

                        $assigned_location = $items_data[$filename]['location'] ?? $sample_buildings[crc32($filename) % count($sample_buildings)];
                        $custody_status    = $items_data[$filename]['status'] ?? 'IN CUSTODY';
                        $report_type       = $items_data[$filename]['report_type'] ?? 'LOST';
                        $is_claimed        = ($custody_status === 'CLAIMED');

                        // Resolve submitted date and time from item metadata or file modification time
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
                    <!-- SINGLE ITEM CARD -->
                    <article
                        class="glass-panel item-card"
                        data-title="<?php echo htmlspecialchars(strtolower($display_name), ENT_QUOTES, 'UTF-8'); ?>"
                        data-location="<?php echo htmlspecialchars(strtolower($assigned_location), ENT_QUOTES, 'UTF-8'); ?>"
                        data-status="<?php echo htmlspecialchars($badge_text, ENT_QUOTES, 'UTF-8'); ?>">
                        <span class="badge <?php echo $badge_class; ?>">
                            <?php echo $badge_text; ?>
                        </span>
                        <div
                            class="card-img-wrapper"
                            title="Click to view larger image"
                            onclick="openImageLightbox(<?php echo htmlspecialchars(json_encode($img_path), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($display_name), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($badge_text), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($assigned_location), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($submitted_label), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode($claim_url), ENT_QUOTES, 'UTF-8'); ?>, <?php echo $is_claimed ? 'true' : 'false'; ?>)">
                            <img src="<?php echo htmlspecialchars($img_path); ?>" alt="<?php echo htmlspecialchars($display_name); ?>">
                        </div>
                        <div class="card-content">
                            <h3><?php echo htmlspecialchars($display_name); ?></h3>
                            <span class="submitted-timestamp">🕒 <?php echo htmlspecialchars($submitted_label); ?></span>
                            <div class="location-badge">
                                <span class="pin-icon">📍</span>
                                <span class="building-name"><?php echo htmlspecialchars($assigned_location); ?></span>
                            </div>
                            <button
                                class="btn-claim <?php echo $is_claimed ? 'claimed-btn' : ''; ?>"
                                onclick="window.location.href='<?php echo htmlspecialchars($claim_url, ENT_QUOTES, 'UTF-8'); ?>'">
                                <?php echo $is_claimed ? 'Claimed (View Details)' : 'Claim Item'; ?>
                            </button>
                        </div>
                    </article>
                <?php 
                    endforeach;
                ?>
                    <div class="glass-panel no-match-box" id="noMatchBox">
                        <p style="color: #64748b; font-size: 1rem; margin-bottom: 0.5rem;">No items match your current search or status filter.</p>
                        <button type="button" id="resetFiltersBtn" style="background: none; border: none; color: var(--olfu-green); font-weight: 700; cursor: pointer; text-decoration: underline;">Reset search &amp; filters</button>
                    </div>
                <?php
                else: 
                ?>
                    <div class="glass-panel" style="grid-column: 1 / -1; text-align: center; padding: 4rem 1.5rem; border-radius: 14px; border: 2px dashed #cbd5e1;">
                        <p style="color: #64748b; font-size: 1.1rem; margin-bottom: 0.5rem;">No lost or found items reported at the moment.</p>
                        <a href="report.php" style="color: var(--olfu-green); font-weight: 700; text-decoration: none;">Report an item now &rarr;</a>
                    </div>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <!-- AUTHENTICATION GATEWAY PROMPT (WHEN LOGGED OUT) -->
            <section class="glass-panel auth-gate-box">
                <div style="font-size: 2.5rem; margin-bottom: 0.6rem;">🔒</div>
                <h3 class="auth-gate-title">OLFU Account Required</h3>
                <p class="auth-gate-text">To view detailed photos of lost items, inspect campus locations, and file recovery claims, please sign in using your official Our Lady of Fatima University account.</p>
                <div class="auth-gate-actions">
                    <a href="backend/login/login.php" class="btn-auth-login">Sign In with OLFU Account</a>
                    <a href="backend/login/signup.php" class="btn-auth-register">Register Account</a>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <!-- ENHANCED MULTI-COLUMN GREEN UNIVERSITY FOOTER -->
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

    <!-- MODAL POPUP: LARGE ITEM IMAGE LIGHTBOX WITH BLURRED BACKDROP -->
    <div id="imageLightboxModal" class="modal" onclick="handleLightboxBackdropClick(event)">
        <div class="glass-panel modal-content lightbox-card">
            <button type="button" class="close-btn" onclick="closeImageLightbox()" aria-label="Close image preview">&times;</button>
            <div style="display: flex; align-items: center; gap: 0.6rem; flex-wrap: wrap;">
                <span id="lightboxBadge" class="badge badge-lost" style="position: static;">LOST</span>
                <h3 id="lightboxTitle" style="color: var(--text-primary); font-size: 1.2rem; font-weight: 800; text-transform: capitalize;">Item Preview</h3>
            </div>

            <div class="lightbox-img-box">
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
        </div>
    </div>

    <!-- MODAL POPUPS: CONTACT US -->
    <div id="contactModal" class="modal">
        <div class="glass-panel modal-content">
            <button type="button" class="close-btn" onclick="closeContactModal()">&times;</button>
            <h3 style="color: var(--olfu-green); font-size: 1.2rem; margin-bottom: 0.6rem;">📞 Campus Help Desk</h3>
            <p style="font-size: 0.85rem; color: #64748b; line-height: 1.5; margin-bottom: 1rem;">For immediate concerns regarding lost valuables (wallets, laptops, phones), reach out directly to campus units:</p>
            <div style="display: flex; flex-direction: column; gap: 0.75rem; font-size: 0.85rem;">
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

    <!-- MODAL POPUPS: CLAIMING GUIDELINES -->
    <div id="guidelinesModal" class="modal">
        <div class="glass-panel modal-content">
            <button type="button" class="close-btn" onclick="closeGuidelinesModal()">&times;</button>
            <h3 style="color: var(--olfu-green); font-size: 1.2rem; margin-bottom: 0.6rem;">📋 Claiming Guidelines</h3>
            <ul style="padding-left: 1.2rem; font-size: 0.85rem; color: #475569; display: flex; flex-direction: column; gap: 0.5rem; line-height: 1.45;">
                <li><strong>Valid ID Required:</strong> Always present your official OLFU Student ID or Faculty RFID card.</li>
                <li><strong>Proof of Ownership:</strong> Be ready to unlock electronic devices or identify unique marks (stickers, case scratches, inside items).</li>
                <li><strong>Turnover Period:</strong> Unclaimed items are securely logged and stored at the Security Desk for 60 days before institutional review.</li>
            </ul>
        </div>
    </div>

    <!-- MODAL POPUPS: CAMPUS MAP & DIRECTORY -->
    <div id="buildingsModal" class="modal">
        <div class="glass-panel modal-content">
            <button type="button" class="close-btn" onclick="closeBuildingsModal()">&times;</button>
            <h3 style="color: var(--olfu-green); font-size: 1.2rem; margin-bottom: 0.4rem;">🗺️ Antipolo Campus Map &amp; Directory</h3>
            <p class="zoom-instruction">🔍 Click the map to zoom in, then click and drag to pan across different areas.</p>
            
            <div class="campus-map-wrapper" id="mapWrapper">
                <img src="frontend/assets/images/OLFU Antipolo Campus Map.jpg" alt="OLFU Antipolo Campus Map" class="campus-map-img" id="mapImage">
            </div>

            <div style="background: var(--olfu-light); border: 1px solid #bbf7d0; padding: 0.85rem 1rem; border-radius: 10px; font-size: 0.82rem; color: #004428; line-height: 1.45;">
                💡 <strong>Tip:</strong> All items recovered from any building listed above are logged and secured at the <strong>Main Security Desk (Gate 1)</strong>.
            </div>
        </div>
    </div>

    <!-- JAVASCRIPT: UI CONTROLLERS, USER MENU, LIGHTBOX, SEARCH/FILTER & MAP ZOOM -->
    <script>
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

        // ======================================================================
        // USER GREETING DROPDOWN ("Hi, Cloue" -> Change Password / Log Out)
        // ======================================================================
        const userGreetingBtn = document.getElementById('userGreetingBtn');
        const userDropdownMenu = document.getElementById('userDropdownMenu');

        if (userGreetingBtn && userDropdownMenu) {
            userGreetingBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                const isOpen = userDropdownMenu.classList.toggle('active');
                userGreetingBtn.classList.toggle('open', isOpen);
                userGreetingBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });

            document.addEventListener('click', function(e) {
                if (!userDropdownMenu.contains(e.target) && !userGreetingBtn.contains(e.target)) {
                    userDropdownMenu.classList.remove('active');
                    userGreetingBtn.classList.remove('open');
                    userGreetingBtn.setAttribute('aria-expanded', 'false');
                }
            });
        }

        // ======================================================================
        // LARGE IMAGE LIGHTBOX WITH BLURRED BACKDROP
        // ======================================================================
        const imageLightboxModal = document.getElementById('imageLightboxModal');
        const lightboxImage = document.getElementById('lightboxImage');
        const lightboxTitle = document.getElementById('lightboxTitle');
        const lightboxBadge = document.getElementById('lightboxBadge');
        const lightboxLocation = document.getElementById('lightboxLocation');
        const lightboxTimestamp = document.getElementById('lightboxTimestamp');
        const lightboxClaimLink = document.getElementById('lightboxClaimLink');

        function openImageLightbox(imgSrc, title, status, location, timestamp, claimUrl, isClaimed) {
            lightboxImage.src = imgSrc;
            lightboxImage.alt = title;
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

            lightboxClaimLink.href = claimUrl;
            lightboxClaimLink.textContent = isClaimed ? 'Claimed (View Details)' : 'Claim Item';
            lightboxClaimLink.className = 'btn-claim' + (isClaimed ? ' claimed-btn' : '');

            imageLightboxModal.style.display = 'flex';
        }

        function closeImageLightbox() {
            imageLightboxModal.style.display = 'none';
            lightboxImage.src = '';
        }

        function handleLightboxBackdropClick(event) {
            if (event.target === imageLightboxModal) {
                closeImageLightbox();
            }
        }

        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape' && imageLightboxModal && imageLightboxModal.style.display === 'flex') {
                closeImageLightbox();
            }
        });

        // ======================================================================
        // REAL-TIME SEARCH & STATUS FILTER CONTROLLER (ALL / LOST / FOUND / CLAIMED)
        // ======================================================================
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

        // ======================================================================
        // INTERACTIVE CAMPUS MAP ZOOM & DRAG (PANNING) CONTROLLER
        // ======================================================================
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