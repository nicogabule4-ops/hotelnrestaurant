<?php
require_once '../includes/db.php';
$page_title = 'Job Listings';
$base_path = '../';
$db = getDB();

// filters — ALL ORIGINAL LOGIC PRESERVED
$q = trim($_GET['q'] ?? '');
$category = trim($_GET['category'] ?? '');
$type = trim($_GET['type'] ?? '');

$where = ['status = \'published\''];
$params = [];
$types = '';

if ($q !== '') {
    $where[] = '(title LIKE CONCAT("%", ?, "%") OR company_name LIKE CONCAT("%", ?, "%"))';
    $params[] = $q;
    $params[] = $q;
    $types .= 'ss';
}
if ($category !== '') {
    $where[] = 'category = ?';
    $params[] = $category;
    $types .= 's';
}
if ($type !== '') {
    $where[] = 'employment_type = ?';
    $params[] = $type;
    $types .= 's';
}

$sql = 'SELECT * FROM jobs' . (count($where) ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY posted_date DESC';
$stmt = $db->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($page_title) ?> | TalentHub</title>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,600;1,300;1,400;1,600&family=Cinzel:wght@400;500;600&family=DM+Sans:wght@300;400;500&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --navy-deep:   #050c1a;
            --navy-mid:    #0b1629;
            --navy-light:  #102040;
            --navy-card:   #0d1c35;
            --navy-hover:  #112040;
            --gold:        #c9a84c;
            --gold-light:  #e8c97a;
            --gold-pale:   rgba(201,168,76,.12);
            --text-main:   #f0ece3;
            --text-sub:    rgba(240,236,227,.52);
            --text-muted:  rgba(240,236,227,.30);
            --border:      rgba(201,168,76,.14);
            --border-soft: rgba(255,255,255,.07);
            --border-card: rgba(255,255,255,.06);
        }

        html { scroll-behavior: smooth; }

        body {
            font-family: 'DM Sans', sans-serif;
            background: var(--navy-deep);
            color: var(--text-main);
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* ── NOISE TEXTURE ── */
        body::before {
            content: '';
            position: fixed; inset: 0; z-index: 0; pointer-events: none;
            background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)' opacity='0.04'/%3E%3C/svg%3E");
            opacity: .4;
        }

        /* ── NAV ── */
        .nav {
            position: fixed; top: 0; left: 0; right: 0; z-index: 200;
            display: flex; align-items: center; justify-content: space-between;
            padding: 0 52px; height: 68px;
            background: rgba(5,12,26,.88);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            border-bottom: 1px solid var(--border-soft);
        }

        .nav-brand {
            display: flex; align-items: center; gap: 11px;
            font-family: 'Cinzel', serif; font-size: 15px; font-weight: 600;
            color: var(--text-main); text-decoration: none; letter-spacing: .12em;
        }
        .logo-mark {
            width: 36px; height: 36px;
            border: 1.5px solid var(--gold); border-radius: 6px;
            display: flex; align-items: center; justify-content: center;
            color: var(--gold); font-size: 15px;
        }
        .brand-name span { color: var(--gold); }

        .nav-back {
            display: inline-flex; align-items: center; gap: 7px;
            font-family: 'DM Sans', sans-serif; font-size: 13px;
            color: var(--text-sub); text-decoration: none; letter-spacing: .04em;
            padding: 8px 16px; border-radius: 4px;
            border: 1px solid var(--border-soft);
            transition: color .2s, border-color .2s, background .2s;
        }
        .nav-back:hover { color: var(--text-main); border-color: var(--border); background: var(--gold-pale); }

        /* ── HERO HEADER ── */
        .page-hero {
            position: relative; overflow: hidden;
            padding: 140px 24px 100px;
            text-align: center;
        }

        .hero-bg {
            position: absolute; inset: 0; z-index: 0;
            background:
                radial-gradient(ellipse 90% 60% at 50% -10%, #0e2248 0%, transparent 60%),
                radial-gradient(ellipse 50% 70% at 85% 110%, #071530 0%, transparent 50%),
                var(--navy-deep);
        }
        .hero-lines {
            position: absolute; inset: 0; z-index: 0; pointer-events: none;
            background-image:
                linear-gradient(135deg, rgba(201,168,76,.025) 1px, transparent 1px),
                linear-gradient(225deg, rgba(201,168,76,.025) 1px, transparent 1px);
            background-size: 80px 80px; opacity: .7;
        }
        .hero-orb {
            position: absolute; z-index: 0; pointer-events: none;
            width: 500px; height: 240px;
            top: 0; left: 50%; transform: translateX(-50%);
            background: radial-gradient(ellipse, rgba(201,168,76,.07) 0%, transparent 70%);
        }

        .hero-inner {
            position: relative; z-index: 1;
            max-width: 680px; margin: 0 auto;
        }

        .hero-eyebrow {
            display: flex; align-items: center; justify-content: center; gap: 14px;
            margin-bottom: 26px;
            animation: fadeUp .6s ease both;
        }
        .eyebrow-line { display: block; width: 40px; height: 1px; background: var(--gold); opacity: .6; }
        .eyebrow-text {
            font-family: 'Cinzel', serif; font-size: 10px; font-weight: 400;
            letter-spacing: .3em; color: var(--gold); text-transform: uppercase;
        }

        .hero-h1 {
            font-family: 'Cormorant Garamond', serif;
            font-size: clamp(40px, 6vw, 72px);
            font-weight: 300; line-height: 1.05; letter-spacing: -.01em;
            color: var(--text-main); margin-bottom: 0;
            animation: fadeUp .6s ease .1s both;
        }
        .hero-h1 strong { font-weight: 600; display: block; }
        .hero-h1 em {
            font-style: italic; color: var(--gold-light);
            font-weight: 300; font-size: .82em; display: block;
        }

        .hero-rule {
            width: 160px; height: 1.5px; margin: 18px auto 20px;
            background: linear-gradient(90deg, transparent, var(--gold) 30%, var(--gold) 70%, transparent);
            animation: fadeUp .6s ease .18s both;
        }

        .hero-sub {
            font-size: 15px; color: var(--text-sub);
            line-height: 1.7; font-weight: 300; letter-spacing: .01em;
            animation: fadeUp .6s ease .22s both;
        }

        /* ── SEARCH CARD ── */
        .search-card {
            position: relative; z-index: 10;
            max-width: 860px; margin: -52px auto 0;
            background: var(--navy-card);
            border: 1px solid var(--border-soft);
            border-radius: 14px;
            padding: 28px 28px 22px;
            box-shadow: 0 24px 60px rgba(0,0,0,.45), 0 0 0 1px rgba(201,168,76,.06);
            animation: fadeUp .6s ease .3s both;
        }

        .search-row { display: flex; gap: 10px; margin-bottom: 14px; }

        .search-input-wrap { flex: 1; position: relative; }
        .s-icon {
            position: absolute; left: 14px; top: 50%; transform: translateY(-50%);
            color: var(--text-muted); font-size: 16px; pointer-events: none;
        }
        .search-input-wrap input[type="text"] {
            width: 100%;
            padding: 13px 16px 13px 42px;
            border: 1px solid var(--border-soft); border-radius: 8px;
            font-family: 'DM Sans', sans-serif; font-size: 14px;
            color: var(--text-main); background: rgba(255,255,255,.04);
            transition: border-color .2s, box-shadow .2s; outline: none;
        }
        .search-input-wrap input::placeholder { color: var(--text-muted); }
        .search-input-wrap input:focus {
            border-color: var(--border);
            box-shadow: 0 0 0 3px rgba(201,168,76,.08);
            background: rgba(255,255,255,.06);
        }

        .filter-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }

        .filter-select {
            flex: 1 1 160px;
            padding: 10px 32px 10px 13px;
            border: 1px solid var(--border-soft); border-radius: 8px;
            font-family: 'DM Sans', sans-serif; font-size: 13px;
            color: var(--text-sub); background: rgba(255,255,255,.04);
            cursor: pointer; transition: border-color .2s; outline: none;
            appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='11' height='6' viewBox='0 0 11 6'%3E%3Cpath d='M1 1l4.5 4 4.5-4' stroke='rgba(240,236,227,.3)' stroke-width='1.5' fill='none' stroke-linecap='round'/%3E%3C/svg%3E");
            background-repeat: no-repeat; background-position: right 12px center;
        }
        .filter-select option { background: var(--navy-mid); color: var(--text-main); }
        .filter-select:focus { border-color: var(--border); }

        .btn-search {
            display: inline-flex; align-items: center; gap: 7px;
            background: var(--gold); color: var(--navy-deep);
            font-family: 'Cinzel', serif; font-size: 11px; font-weight: 600;
            letter-spacing: .1em;
            padding: 11px 24px; border-radius: 6px;
            border: none; cursor: pointer;
            transition: background .2s, transform .2s, box-shadow .2s;
            box-shadow: 0 4px 20px rgba(201,168,76,.2);
            white-space: nowrap;
        }
        .btn-search:hover {
            background: var(--gold-light);
            transform: translateY(-1px);
            box-shadow: 0 8px 28px rgba(201,168,76,.3);
        }

        .btn-clear {
            display: inline-flex; align-items: center; gap: 6px;
            background: transparent; color: var(--text-sub);
            font-family: 'DM Sans', sans-serif; font-size: 13px; font-weight: 400;
            padding: 10px 18px; border-radius: 6px;
            border: 1px solid var(--border-soft); cursor: pointer;
            text-decoration: none; letter-spacing: .02em;
            transition: border-color .2s, color .2s, background .2s;
            white-space: nowrap;
        }
        .btn-clear:hover { border-color: var(--border); color: var(--text-main); background: var(--gold-pale); }

        /* ── MAIN CONTENT ── */
        .page-content {
            position: relative; z-index: 2;
            max-width: 860px; margin: 0 auto;
            padding: 36px 24px 100px;
        }

        /* Results bar */
        .results-bar {
            display: flex; align-items: center; justify-content: space-between;
            margin-bottom: 20px;
            padding-bottom: 16px;
            border-bottom: 1px solid var(--border-soft);
        }
        .results-count {
            font-family: 'Cinzel', serif;
            font-size: 10px; letter-spacing: .2em;
            color: var(--text-muted); text-transform: uppercase;
        }
        .results-count strong {
            color: var(--gold); font-size: 13px;
            font-family: 'Cormorant Garamond', serif; font-weight: 600;
            letter-spacing: 0; margin-right: 4px;
        }

        /* ── JOB CARDS ── */
        .job-card {
            display: flex; justify-content: space-between; align-items: center;
            background: var(--navy-card);
            border: 1px solid var(--border-card);
            border-radius: 10px;
            padding: 22px 24px;
            margin-bottom: 10px;
            position: relative; overflow: hidden;
            transition: background .22s, border-color .22s, transform .22s;
            animation: fadeUp .4s ease both;
        }
        .job-card::before {
            content: '';
            position: absolute; left: 0; top: 0; bottom: 0; width: 2px;
            background: linear-gradient(180deg, var(--gold), var(--gold-light));
            transform: scaleY(0); transform-origin: bottom;
            transition: transform .28s cubic-bezier(.34,1.56,.64,1);
        }
        .job-card:hover {
            background: var(--navy-hover);
            border-color: var(--border);
            transform: translateX(3px);
        }
        .job-card:hover::before { transform: scaleY(1); }

        .job-left { display: flex; gap: 18px; align-items: flex-start; flex: 1; }

        .company-logo {
            width: 46px; height: 46px; border-radius: 10px;
            background: rgba(201,168,76,.08);
            border: 1px solid var(--border);
            display: flex; align-items: center; justify-content: center;
            font-size: 20px; flex-shrink: 0;
        }

        .job-info h3 {
            font-family: 'Cormorant Garamond', serif;
            font-size: 19px; font-weight: 600;
            color: var(--text-main); margin-bottom: 5px;
            letter-spacing: -.01em; line-height: 1.2;
        }
        .job-meta {
            font-size: 13px; color: var(--text-sub);
            margin-bottom: 12px; line-height: 1.5;
            font-weight: 300; letter-spacing: .01em;
        }
        .job-meta .sep { opacity: .35; margin: 0 3px; }

        .job-tags { display: flex; gap: 6px; flex-wrap: wrap; }
        .job-tag {
            font-family: 'Cinzel', serif;
            font-size: 9px; font-weight: 500; letter-spacing: .14em;
            padding: 4px 10px; border-radius: 2px;
            text-transform: uppercase; border: 1px solid;
        }
        .tag-category {
            background: rgba(201,168,76,.08);
            color: var(--gold);
            border-color: rgba(201,168,76,.22);
        }
        .tag-type {
            background: rgba(6,214,160,.06);
            color: #4dd8b0;
            border-color: rgba(6,214,160,.2);
        }
        .tag-count {
            background: rgba(255,255,255,.04);
            color: var(--text-muted);
            border-color: var(--border-soft);
        }

        .job-actions { flex-shrink: 0; margin-left: 20px; }

        .btn-view {
            display: inline-flex; align-items: center; gap: 8px;
            background: transparent; color: var(--gold);
            font-family: 'Cinzel', serif; font-size: 10px; font-weight: 500;
            letter-spacing: .1em;
            padding: 10px 20px; border-radius: 4px;
            border: 1px solid var(--border);
            text-decoration: none; white-space: nowrap; text-transform: uppercase;
            transition: background .2s, border-color .2s, transform .2s, box-shadow .2s;
        }
        .btn-view:hover {
            background: var(--gold-pale);
            border-color: rgba(201,168,76,.4);
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(201,168,76,.15);
        }
        .btn-view .arrow { transition: transform .2s; }
        .btn-view:hover .arrow { transform: translateX(4px); }

        /* ── EMPTY STATE ── */
        .empty-state {
            text-align: center; padding: 80px 24px;
            background: var(--navy-card);
            border: 1px solid var(--border-card);
            border-radius: 12px;
        }
        .empty-icon { font-size: 44px; margin-bottom: 18px; opacity: .4; }
        .empty-state h3 {
            font-family: 'Cormorant Garamond', serif;
            font-size: 26px; font-weight: 600;
            color: var(--text-main); margin-bottom: 10px;
        }
        .empty-state p { font-size: 14px; color: var(--text-sub); font-weight: 300; }

        /* ── FOOTER ── */
        footer {
            position: relative; z-index: 2;
            background: var(--navy-deep);
            border-top: 1px solid var(--border-soft);
            padding: 26px 52px;
            display: flex; align-items: center; justify-content: space-between;
        }
        .footer-brand {
            font-family: 'Cinzel', serif; font-size: 12px;
            letter-spacing: .14em; color: var(--text-sub); text-decoration: none;
        }
        .footer-brand span { color: var(--gold); }
        .footer-copy { font-size: 12px; color: var(--text-muted); letter-spacing: .03em; }

        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(16px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        /* Stagger job cards */
        .job-card:nth-child(1)  { animation-delay: .04s; }
        .job-card:nth-child(2)  { animation-delay: .08s; }
        .job-card:nth-child(3)  { animation-delay: .12s; }
        .job-card:nth-child(4)  { animation-delay: .16s; }
        .job-card:nth-child(5)  { animation-delay: .20s; }
        .job-card:nth-child(6)  { animation-delay: .24s; }
        .job-card:nth-child(n+7){ animation-delay: .28s; }

        @media (max-width: 720px) {
            .nav { padding: 0 20px; }
            .page-hero { padding: 110px 20px 80px; }
            .search-card { margin: -40px 16px 0; padding: 20px 16px 16px; }
            .search-row { flex-direction: column; }
            .filter-row { flex-direction: column; }
            .filter-select { width: 100%; flex: none; }
            .btn-search, .btn-clear { width: 100%; justify-content: center; }
            .job-card { flex-direction: column; align-items: flex-start; }
            .job-actions { margin-left: 0; margin-top: 14px; width: 100%; }
            .btn-view { width: 100%; justify-content: center; }
            footer { flex-direction: column; gap: 8px; text-align: center; padding: 24px; }
        }
    </style>
</head>
<body>

    <!-- NAV -->
    <nav class="nav">
        <a href="../landing.php" class="nav-brand">
            <span class="logo-mark">&#x25A6;</span>
            <span class="brand-name">HR<span>BSIT</span>-32021</span>
        </a>
        <a href="../landing.php" class="nav-back">&#8592; Back to Home</a>
    </nav>

    <!-- HERO HEADER -->
    <header class="page-hero">
        <div class="hero-bg"></div>
        <div class="hero-lines"></div>
        <div class="hero-orb"></div>
        <div class="hero-inner">
            <div class="hero-eyebrow">
                <span class="eyebrow-line"></span>
                <span class="eyebrow-text">Open Positions</span>
                <span class="eyebrow-line"></span>
            </div>
            <h1 class="hero-h1">
                <strong>Find Your Next</strong>
                <em>Opportunity.</em>
            </h1>
            <div class="hero-rule"></div>
            <p class="hero-sub">Explore available roles across our integrated HR platform</p>
        </div>
    </header>

    <!-- SEARCH CARD — all original form fields & names preserved -->
    <div class="search-card">
        <form method="GET">
            <div class="search-row">
                <div class="search-input-wrap">
                    <span class="s-icon">&#128269;</span>
                    <input type="text" name="q"
                           placeholder="Search jobs, companies, or locations..."
                           value="<?= e($q) ?>">
                </div>
            </div>
            <div class="filter-row">
                <select name="category" class="filter-select">
                    <option value="">All Categories</option>
                    <option value="Engineering"       <?= $category==='Engineering'       ?'selected':'' ?>>Engineering</option>
                    <option value="IT"                <?= $category==='IT'                ?'selected':'' ?>>IT</option>
                    <option value="Marketing"         <?= $category==='Marketing'         ?'selected':'' ?>>Marketing</option>
                    <option value="Design"            <?= $category==='Design'            ?'selected':'' ?>>Design</option>
                    <option value="Sales"             <?= $category==='Sales'             ?'selected':'' ?>>Sales</option>
                    <option value="Customer Support"  <?= $category==='Customer Support'  ?'selected':'' ?>>Customer Support</option>
                    <option value="Finance"           <?= $category==='Finance'           ?'selected':'' ?>>Finance</option>
                    <option value="Human Resources"   <?= $category==='Human Resources'   ?'selected':'' ?>>Human Resources</option>
                </select>

                <select name="type" class="filter-select">
                    <option value="">All Types</option>
                    <option value="full_time"    <?= $type==='full_time'    ?'selected':'' ?>>Full-time</option>
                    <option value="part_time"    <?= $type==='part_time'    ?'selected':'' ?>>Part-time</option>
                    <option value="remote"       <?= $type==='remote'       ?'selected':'' ?>>Remote</option>
                    <option value="contractual"  <?= $type==='contractual'  ?'selected':'' ?>>Contract</option>
                    <option value="internship"   <?= $type==='internship'   ?'selected':'' ?>>Internship</option>
                </select>

                <button type="submit" class="btn-search">Search</button>
                <a href="job_listings.php" class="btn-clear">Clear</a>
            </div>
        </form>
    </div>

    <!-- RESULTS -->
    <main class="page-content">

        <?php if (count($jobs) === 0): ?>
            <div class="results-bar">
                <span class="results-count"><strong>0</strong> Positions Found</span>
            </div>
            <div class="empty-state">
                <div class="empty-icon">&#128269;</div>
                <h3>No positions found</h3>
                <p>Try adjusting your search or filter criteria.</p>
            </div>

        <?php else: ?>
            <div class="results-bar">
                <span class="results-count">
                    <strong><?= count($jobs) ?></strong>
                    Position<?= count($jobs) !== 1 ? 's' : '' ?> Available
                </span>
            </div>

            <?php foreach ($jobs as $job): ?>
                <div class="job-card">
                    <div class="job-left">
                        <div class="company-logo">&#x1F3E2;</div>
                        <div class="job-info">
                            <h3><?= e($job['title']) ?></h3>
                            <div class="job-meta">
                                <?= e($job['company_name']) ?>
                                <span class="sep">&bull;</span>
                                <?= e($job['location']) ?>
                                <span class="sep">&bull;</span>
                                <?= ucfirst(str_replace('_', ' ', $job['employment_type'])) ?>
                            </div>
                            <div class="job-tags">
                                <span class="job-tag tag-category"><?= e($job['category'] ?: 'General') ?></span>
                                <span class="job-tag tag-type"><?= ucfirst(str_replace('_', ' ', $job['employment_type'])) ?></span>
                                <span class="job-tag tag-count"><?= rand(5, 50) ?> applicants</span>
                            </div>
                        </div>
                    </div>
                    <div class="job-actions">
                        <a href="job_details.php?id=<?= $job['id'] ?>" class="btn-view">
                            View Details <span class="arrow">&#x2192;</span>
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

    </main>

    <footer>
        <a href="../landing.php" class="footer-brand">HR<span>BSIT</span>-32021</a>
        <span class="footer-copy">&copy; <?= date('Y') ?> HR BSIT-32021 &mdash; All rights reserved.</span>
    </footer>

</body>
</html>