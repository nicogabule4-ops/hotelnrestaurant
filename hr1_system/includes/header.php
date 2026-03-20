<?php
// includes/header.php
$current_page = basename($_SERVER['PHP_SELF'], '.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($page_title) ? e($page_title) . ' | HR1 System' : 'HR1 - Talent Acquisition & Workforce Entry' ?></title>
    <link rel="stylesheet" href="<?= isset($base_path) ? $base_path : '' ?>assets/css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
</head>
<body>

<div class="layout">
    <!-- SIDEBAR -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <div class="brand-icon">
                <svg width="28" height="28" viewBox="0 0 28 28" fill="none">
                    <rect width="28" height="28" rx="8" fill="#1565C0"/>
                    <path d="M14 6C10.686 6 8 8.686 8 12C8 14.21 9.19 16.13 11 17.19V20C11 20.55 11.45 21 12 21H16C16.55 21 17 20.55 17 20V17.19C18.81 16.13 20 14.21 20 12C20 8.686 17.314 6 14 6Z" fill="white"/>
                    <rect x="12" y="21" width="4" height="1.5" rx="0.75" fill="white"/>
                </svg>
            </div>
            <div class="brand-text">
                <span class="brand-name">HR1 System</span>
                <span class="brand-sub">Hotel & Restaurant</span>
            </div>
        </div>

        <div class="sidebar-user">
            <div class="user-avatar"><?= strtoupper(substr($_SESSION['user_name'] ?? 'U', 0, 1)) ?></div>
            <div class="user-info">
                <span class="user-name"><?= e($_SESSION['user_name'] ?? 'User') ?></span>
                <span class="user-role"><?= ucwords(str_replace('_', ' ', $_SESSION['user_role'] ?? '')) ?></span>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-label">Main Navigation</div>
            <a href="<?= isset($base_path) ? $base_path : '' ?>index.php" class="nav-item <?= $current_page === 'index' ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                    <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                </svg>
                <span>Dashboard</span>
            </a>
            
            <div class="nav-label">HR1 Modules</div>
            
            <a href="<?= isset($base_path) ? $base_path : '' ?>modules/applicants.php" class="nav-item <?= $current_page === 'applicants' ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
                <span>Applicant Management</span>
            </a>
            
            <a href="<?= isset($base_path) ? $base_path : '' ?>modules/recruitment.php" class="nav-item <?= $current_page === 'recruitment' ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
                </svg>
                <span>Recruitment Management</span>
            </a>
            <!-- Job portal links removed per user request -->
            
            <a href="<?= isset($base_path) ? $base_path : '' ?>modules/onboarding.php" class="nav-item <?= $current_page === 'onboarding' ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.27 12 19.79 19.79 0 0 1 1.17 3.38 2 2 0 0 1 3.16 1h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L7.09 8.91"/>
                    <path d="M16 3h5v5M21 3l-7 7"/>
                </svg>
                <span>New Hire Onboarding</span>
            </a>
            
            <a href="<?= isset($base_path) ? $base_path : '' ?>modules/performance.php" class="nav-item <?= $current_page === 'performance' ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                </svg>
                <span>Performance Management</span>
            </a>
            
            <a href="<?= isset($base_path) ? $base_path : '' ?>modules/recognition.php" class="nav-item <?= $current_page === 'recognition' ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
                </svg>
                <span>Social Recognition</span>
            </a>
        </nav>

        <div class="sidebar-footer">
            <a href="<?= isset($base_path) ? $base_path : '' ?>login.php?logout=1" class="logout-btn">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18">
                    <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                    <polyline points="16 17 21 12 16 7"/>
                    <line x1="21" y1="12" x2="9" y2="12"/>
                </svg>
                <span>Logout</span>
            </a>
        </div>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="main-content">
        <!-- Top Bar -->
        <header class="topbar">
            <button class="sidebar-toggle" onclick="toggleSidebar()">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="22" height="22">
                    <line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/>
                </svg>
            </button>
            <div class="topbar-title">
                <h1><?= isset($page_title) ? e($page_title) : 'Dashboard' ?></h1>
                <span class="breadcrumb">HR1 - Talent Acquisition & Workforce Entry</span>
            </div>
            <div class="topbar-right">
                <span class="current-date" id="currentDate"></span>
            </div>
        </header>

        <!-- Page Content -->
        <div class="page-content">