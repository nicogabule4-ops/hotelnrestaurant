<?php
require_once '../includes/db.php';
$page_title = 'Job Details';
$base_path = '../';
$db = getDB();

// ALL ORIGINAL LOGIC PRESERVED
$id = (int)($_GET['id'] ?? 0);
$job = null;
if ($id) {
    $stmt = $db->prepare('SELECT * FROM jobs WHERE id = ? AND status = \'published\'');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $job = $stmt->get_result()->fetch_assoc();
}
if (!$job) {
    header('Location: job_listings.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($job['title']) ?> | <?= e($page_title) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700;800&family=Outfit:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="<?= $base_path ?>assets/css/style.css" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --ink:      #0a0f1e;
            --accent:   #2563ff;
            --accent2:  #06d6a0;
            --fog:      #f4f6fb;
            --card-bg:  #ffffff;
            --text-sub: #5b6680;
            --border:   rgba(0,0,0,.07);
            --r:        16px;
        }

        body {
            font-family: 'Outfit', sans-serif;
            background: var(--fog);
            color: var(--ink);
            min-height: 100vh;
        }

        /* ── NAV ── */
        .top-nav {
            background: rgba(255,255,255,.85);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border-bottom: 1px solid var(--border);
            padding: 14px 40px;
            display: flex; align-items: center; gap: 14px;
            position: sticky; top: 0; z-index: 50;
        }
        .top-nav .back {
            display: inline-flex; align-items: center; gap: 6px;
            color: var(--text-sub); font-size: 14px; font-weight: 500;
            text-decoration: none; padding: 7px 12px;
            border-radius: 8px; transition: background .2s, color .2s;
        }
        .top-nav .back:hover { background: var(--fog); color: var(--ink); }
        .nav-brand {
            display: flex; align-items: center; gap: 8px;
            font-family: 'Syne', sans-serif; font-size: 18px; font-weight: 800;
            color: var(--ink); letter-spacing: -.02em; text-decoration: none;
        }
        .brand-mark {
            width: 30px; height: 30px; border-radius: 9px;
            background: var(--accent);
            display: flex; align-items: center; justify-content: center;
            font-size: 14px;
        }

        /* ── HERO HEADER ── */
        .job-hero {
            background: var(--ink);
            padding: 52px 24px 96px;
            position: relative; overflow: hidden;
        }
        .job-hero::before {
            content: '';
            position: absolute; inset: 0;
            background:
                radial-gradient(ellipse 55% 90% at 5% 50%,  rgba(37,99,255,.18) 0%, transparent 55%),
                radial-gradient(ellipse 45% 70% at 90% 60%, rgba(6,214,160,.12) 0%, transparent 50%);
        }
        .hero-grid {
            position: absolute; inset: 0;
            background-image:
                linear-gradient(rgba(255,255,255,.04) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255,255,255,.04) 1px, transparent 1px);
            background-size: 40px 40px;
        }
        .job-hero-inner {
            position: relative; z-index: 1;
            max-width: 860px; margin: 0 auto;
            animation: fadeUp .5s ease both;
        }
        .hero-breadcrumb {
            font-size: 13px; color: rgba(255,255,255,.45);
            margin-bottom: 18px; display: flex; align-items: center; gap: 6px;
        }
        .hero-breadcrumb a { color: rgba(255,255,255,.55); text-decoration: none; }
        .hero-breadcrumb a:hover { color: #fff; }
        .hero-breadcrumb .sep { opacity: .4; }

        .job-hero h1 {
            font-family: 'Syne', sans-serif;
            font-size: clamp(26px, 4.5vw, 40px);
            font-weight: 800; letter-spacing: -.03em;
            color: #fff; margin-bottom: 18px; line-height: 1.1;
        }

        .hero-meta {
            display: flex; flex-wrap: wrap; gap: 10px; align-items: center;
        }
        .hero-chip {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 13px; border-radius: 99px;
            font-size: 13px; font-weight: 500;
            background: rgba(255,255,255,.1);
            border: 1px solid rgba(255,255,255,.15);
            color: rgba(255,255,255,.85);
        }
        .hero-chip.salary {
            background: rgba(6,214,160,.15);
            border-color: rgba(6,214,160,.3);
            color: #6ee7b7;
            font-weight: 600;
        }

        /* ── CONTENT WRAPPER ── */
        .content-wrap {
            max-width: 860px; margin: -52px auto 0;
            padding: 0 24px 80px;
            position: relative; z-index: 10;
        }

        /* Main + Sidebar grid */
        .content-grid {
            display: grid;
            grid-template-columns: 1fr 280px;
            gap: 20px;
            align-items: start;
        }

        /* ── CARDS ── */
        .card {
            background: var(--card-bg);
            border-radius: 20px;
            border: 1px solid var(--border);
            box-shadow: 0 4px 24px rgba(10,15,30,.06);
            overflow: hidden;
            animation: fadeUp .45s ease both;
        }
        .card + .card { margin-top: 16px; }

        .card-body { padding: 28px 28px; }

        .section-label {
            font-size: 11px; font-weight: 700; letter-spacing: .1em;
            text-transform: uppercase; color: var(--text-sub);
            margin-bottom: 8px;
        }
        .section h3 {
            font-family: 'Syne', sans-serif;
            font-size: 19px; font-weight: 700;
            color: var(--ink); margin-bottom: 14px;
            letter-spacing: -.015em;
        }
        .section p {
            font-size: 15px; color: var(--text-sub);
            line-height: 1.75;
        }
        .section { margin-bottom: 28px; }
        .section:last-child { margin-bottom: 0; }

        .divider {
            height: 1px; background: var(--border);
            margin: 24px 0;
        }

        /* ── APPLY BUTTON ── */
        .btn-apply {
            display: flex; align-items: center; justify-content: center; gap: 8px;
            width: 100%;
            background: var(--accent); color: #fff;
            font-family: 'Outfit', sans-serif; font-size: 16px; font-weight: 600;
            padding: 15px 24px; border-radius: 12px;
            text-decoration: none; border: none; cursor: pointer;
            transition: background .2s, transform .2s, box-shadow .2s;
            box-shadow: 0 4px 20px rgba(37,99,255,.28);
            letter-spacing: -.01em;
        }
        .btn-apply:hover {
            background: #1d4ed8;
            transform: translateY(-2px);
            box-shadow: 0 8px 28px rgba(37,99,255,.35);
        }
        .btn-apply .arrow { transition: transform .2s; }
        .btn-apply:hover .arrow { transform: translateX(4px); }

        /* ── SIDEBAR ── */
        .sidebar-card {
            background: var(--card-bg);
            border-radius: 20px;
            border: 1px solid var(--border);
            box-shadow: 0 4px 24px rgba(10,15,30,.06);
            padding: 24px;
            animation: fadeUp .45s ease .1s both;
        }
        .sidebar-card + .sidebar-card { margin-top: 16px; }

        .sidebar-title {
            font-family: 'Syne', sans-serif;
            font-size: 15px; font-weight: 700;
            color: var(--ink); margin-bottom: 18px;
            letter-spacing: -.01em;
        }

        .info-row {
            display: flex; justify-content: space-between; align-items: flex-start;
            padding: 10px 0; border-bottom: 1px solid var(--border);
            gap: 12px;
        }
        .info-row:last-child { border-bottom: none; padding-bottom: 0; }
        .info-row .label {
            font-size: 12px; font-weight: 600; text-transform: uppercase;
            letter-spacing: .07em; color: var(--text-sub);
            flex-shrink: 0;
        }
        .info-row .value {
            font-size: 14px; font-weight: 500; color: var(--ink);
            text-align: right;
        }

        .deadline-box {
            background: #fff7ed;
            border: 1px solid #fed7aa;
            border-radius: 12px;
            padding: 14px 16px;
            display: flex; gap: 10px; align-items: flex-start;
            margin-top: 16px;
        }
        .deadline-icon { font-size: 18px; flex-shrink: 0; }
        .deadline-text { font-size: 13px; color: #92400e; line-height: 1.5; }
        .deadline-text strong { display: block; font-weight: 600; margin-bottom: 2px; }

        /* Company logo placeholder */
        .company-logo-lg {
            width: 56px; height: 56px; border-radius: 14px;
            background: var(--fog); border: 1px solid var(--border);
            display: flex; align-items: center; justify-content: center;
            font-size: 26px; margin-bottom: 12px;
        }
        .company-name-lg {
            font-family: 'Syne', sans-serif;
            font-size: 16px; font-weight: 700; color: var(--ink);
            letter-spacing: -.01em; margin-bottom: 4px;
        }
        .company-sub { font-size: 13px; color: var(--text-sub); }

        /* ── FOOTER ── */
        footer {
            text-align: center; padding: 24px;
            font-size: 13px; color: var(--text-sub);
            border-top: 1px solid var(--border);
        }

        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(18px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        @media (max-width: 720px) {
            .top-nav { padding: 12px 16px; }
            .job-hero { padding: 40px 16px 80px; }
            .content-wrap { padding: 0 16px 60px; }
            .content-grid { grid-template-columns: 1fr; }
            .card-body { padding: 20px; }
            .sidebar-card { margin-top: 0; }
        }
    </style>
</head>
<body>

    <!-- NAV -->
    <nav class="top-nav">
        <a href="job_listings.php" class="back">&#8592; Back to listings</a>
        <a href="../landing.php" class="nav-brand">
            <span class="brand-mark">💼</span>
            TalentHub
        </a>
    </nav>

    <!-- HERO HEADER -->
    <header class="job-hero">
        <div class="hero-grid"></div>
        <div class="job-hero-inner">
            <div class="hero-breadcrumb">
                <a href="../landing.php">Home</a>
                <span class="sep">›</span>
                <a href="job_listings.php">Jobs</a>
                <span class="sep">›</span>
                <span><?= e($job['title']) ?></span>
            </div>

            <h1><?= e($job['title']) ?></h1>

            <div class="hero-meta">
                <span class="hero-chip">🏢 <?= e($job['company_name']) ?></span>
                <span class="hero-chip">📍 <?= e($job['location']) ?></span>
                <span class="hero-chip">💼 <?= ucfirst(str_replace('_', ' ', $job['employment_type'])) ?></span>
                <?php if ($job['salary_range']): ?>
                <span class="hero-chip salary">💰 <?= e($job['salary_range']) ?></span>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- CONTENT -->
    <div class="content-wrap">
        <div class="content-grid">

            <!-- LEFT: Main content -->
            <div>
                <div class="card">
                    <div class="card-body">

                        <!-- Job Description -->
                        <div class="section">
                            <p class="section-label">Overview</p>
                            <h3>Job Description</h3>
                            <p><?= nl2br(e($job['description'])) ?></p>
                        </div>

                        <div class="divider"></div>

                        <!-- Responsibilities -->
                        <div class="section">
                            <p class="section-label">What You'll Do</p>
                            <h3>Responsibilities</h3>
                            <p><?= nl2br(e($job['responsibilities'])) ?></p>
                        </div>

                        <div class="divider"></div>

                        <!-- Qualifications -->
                        <div class="section">
                            <p class="section-label">What We're Looking For</p>
                            <h3>Qualifications</h3>
                            <p><?= nl2br(e($job['qualifications'])) ?></p>
                        </div>

                    </div>
                </div>
            </div>

            <!-- RIGHT: Sidebar -->
            <div>

                <!-- Apply card -->
                <div class="sidebar-card">
                    <a href="apply.php?id=<?= $job['id'] ?>" class="btn-apply">
                        Apply for this Job <span class="arrow">→</span>
                    </a>

                    <?php if ($job['application_deadline']): ?>
                    <div class="deadline-box">
                        <span class="deadline-icon">⏰</span>
                        <div class="deadline-text">
                            <strong>Application Deadline</strong>
                            <?= date('F d, Y', strtotime($job['application_deadline'])) ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="deadline-box">
                        <span class="deadline-icon">📅</span>
                        <div class="deadline-text">
                            <strong>Application Deadline</strong>
                            No deadline specified
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Job Details card -->
                <div class="sidebar-card" style="margin-top:16px;">
                    <div class="sidebar-title">Job Details</div>
                    <div class="info-row">
                        <span class="label">Company</span>
                        <span class="value"><?= e($job['company_name']) ?></span>
                    </div>
                    <div class="info-row">
                        <span class="label">Location</span>
                        <span class="value"><?= e($job['location']) ?></span>
                    </div>
                    <div class="info-row">
                        <span class="label">Type</span>
                        <span class="value"><?= ucfirst(str_replace('_', ' ', $job['employment_type'])) ?></span>
                    </div>
                    <?php if ($job['salary_range']): ?>
                    <div class="info-row">
                        <span class="label">Salary</span>
                        <span class="value" style="color:#059669;font-weight:600;"><?= e($job['salary_range']) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($job['category'])): ?>
                    <div class="info-row">
                        <span class="label">Category</span>
                        <span class="value"><?= e($job['category']) ?></span>
                    </div>
                    <?php endif; ?>
                </div>

            </div>
        </div>
    </div>

    <footer>
        &copy; <?= date('Y') ?> TalentHub &mdash; All rights reserved.
    </footer>

</body>
</html>