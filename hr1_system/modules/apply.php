<?php
require_once '../includes/db.php';
$page_title = 'Apply for Job';
$base_path = '../';
$db = getDB();

// ALL ORIGINAL LOGIC PRESERVED
$job_id = (int)($_GET['id'] ?? 0);
$job = null;
if ($job_id) {
    $stmt = $db->prepare('SELECT * FROM jobs WHERE id = ? AND status = \'published\'');
    $stmt->bind_param('i', $job_id);
    $stmt->execute();
    $job = $stmt->get_result()->fetch_assoc();
}
if (!$job) {
    header('Location: job_listings.php');
    exit;
}

$errors = [];
$success = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name  = trim($_POST['name']         ?? '');
    $email = trim($_POST['email']        ?? '');
    $phone = trim($_POST['phone']        ?? '');
    $cover = trim($_POST['cover_letter'] ?? '');

    if ($name === '') $errors[] = 'Name is required.';
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required.';

    $resume_filename = null;
    if (!empty($_FILES['resume']['name'])) {
        $ext = pathinfo($_FILES['resume']['name'], PATHINFO_EXTENSION);
        $resume_filename = 'resume_' . time() . '.' . $ext;
        move_uploaded_file($_FILES['resume']['tmp_name'], '../uploads/' . $resume_filename);
    }

    if (!$errors) {
        $stmt = $db->prepare('INSERT INTO job_applications (job_id, applicant_name, email, phone, resume_filename, cover_letter) VALUES (?,?,?,?,?,?)');
        $stmt->bind_param('isssss', $job_id, $name, $email, $phone, $resume_filename, $cover);
        $stmt->execute();
        // also add to internal applicants table if not already exists
        $exists = $db->query("SELECT id FROM applicants WHERE email='".$db->real_escape_string($email)."' AND position_applied='".$db->real_escape_string($job['title'])."' LIMIT 1");
        if (!$exists || $exists->num_rows === 0) {
            $parts = explode(' ', $name, 2);
            $first = $db->real_escape_string($parts[0] ?? '');
            $last = $db->real_escape_string($parts[1] ?? '');
            $app_no = 'APP-' . date('Y') . '-' . str_pad(rand(1,999),3,'0',STR_PAD_LEFT);
            $db->query("INSERT INTO applicants (applicant_no, first_name, last_name, email, phone, position_applied, department_id, application_date, status) VALUES ('".$app_no."','$first','$last','".$db->real_escape_string($email)."','".$db->real_escape_string($phone)."','".$db->real_escape_string($job['title'])."',NULL,CURDATE(),'pending')");
        }
        $success = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($page_title) ?> | <?= e($job['title']) ?></title>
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

        /* ── HERO ── */
        .job-hero {
            background: var(--ink);
            padding: 52px 24px 96px;
            position: relative; overflow: hidden;
        }
        .job-hero::before {
            content: '';
            position: absolute; inset: 0;
            background:
                radial-gradient(ellipse 55% 90% at 5%  50%, rgba(37,99,255,.18) 0%, transparent 55%),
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
            max-width: 680px; margin: 0 auto;
            text-align: center;
            animation: fadeUp .5s ease both;
        }
        .hero-breadcrumb {
            font-size: 13px; color: rgba(255,255,255,.4);
            margin-bottom: 18px;
            display: flex; align-items: center; justify-content: center; gap: 6px;
        }
        .hero-breadcrumb a { color: rgba(255,255,255,.55); text-decoration: none; transition: color .2s; }
        .hero-breadcrumb a:hover { color: #fff; }
        .hero-breadcrumb .sep { opacity: .4; }

        .hero-eyebrow {
            display: inline-flex; align-items: center; gap: 7px;
            background: rgba(37,99,255,.18); border: 1px solid rgba(37,99,255,.3);
            color: #93c5fd; font-size: 12px; font-weight: 600;
            padding: 5px 13px; border-radius: 99px;
            letter-spacing: .04em; text-transform: uppercase;
            margin-bottom: 16px;
        }

        .job-hero h1 {
            font-family: 'Syne', sans-serif;
            font-size: clamp(24px, 4vw, 36px);
            font-weight: 800; letter-spacing: -.03em;
            color: #fff; margin-bottom: 16px; line-height: 1.12;
        }
        .hero-chips {
            display: flex; flex-wrap: wrap; gap: 8px;
            justify-content: center;
        }
        .hero-chip {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 5px 12px; border-radius: 99px;
            font-size: 13px; font-weight: 500;
            background: rgba(255,255,255,.09);
            border: 1px solid rgba(255,255,255,.13);
            color: rgba(255,255,255,.8);
        }

        /* ── CONTENT ── */
        .content-wrap {
            max-width: 680px; margin: -52px auto 0;
            padding: 0 24px 80px;
            position: relative; z-index: 10;
        }

        /* ── SUCCESS STATE ── */
        .success-card {
            background: var(--card-bg);
            border-radius: 24px;
            border: 1px solid #bbf7d0;
            box-shadow: 0 8px 40px rgba(10,15,30,.08);
            padding: 56px 40px;
            text-align: center;
            animation: fadeUp .5s ease both;
        }
        .success-icon {
            width: 72px; height: 72px; border-radius: 50%;
            background: #d1fae5; border: 2px solid #6ee7b7;
            display: flex; align-items: center; justify-content: center;
            font-size: 32px; margin: 0 auto 24px;
        }
        .success-card h2 {
            font-family: 'Syne', sans-serif;
            font-size: 24px; font-weight: 800;
            color: var(--ink); margin-bottom: 10px; letter-spacing: -.02em;
        }
        .success-card p { font-size: 15px; color: var(--text-sub); line-height: 1.6; margin-bottom: 28px; }
        .btn-back-listings {
            display: inline-flex; align-items: center; gap: 7px;
            background: var(--accent); color: #fff;
            font-family: 'Outfit', sans-serif; font-size: 15px; font-weight: 600;
            padding: 13px 24px; border-radius: 12px;
            text-decoration: none; transition: background .2s, transform .2s;
            box-shadow: 0 4px 16px rgba(37,99,255,.28);
        }
        .btn-back-listings:hover { background: #1d4ed8; transform: translateY(-2px); }

        /* ── ERROR ALERT ── */
        .error-alert {
            background: #fff1f2; border: 1px solid #fecdd3;
            border-radius: 14px; padding: 16px 20px;
            margin-bottom: 20px;
            animation: fadeUp .4s ease both;
        }
        .error-alert ul { list-style: none; }
        .error-alert ul li {
            font-size: 14px; font-weight: 500; color: #be123c;
            padding: 3px 0;
            display: flex; align-items: center; gap: 8px;
        }
        .error-alert ul li::before { content: '✕'; font-size: 12px; opacity: .7; }

        /* ── FORM CARD ── */
        .form-card {
            background: var(--card-bg);
            border-radius: 24px;
            border: 1px solid var(--border);
            box-shadow: 0 8px 40px rgba(10,15,30,.08);
            overflow: hidden;
            animation: fadeUp .45s ease both;
        }

        .form-card-header {
            padding: 24px 32px;
            border-bottom: 1px solid var(--border);
            display: flex; align-items: center; gap: 12px;
        }
        .form-step-icon {
            width: 38px; height: 38px; border-radius: 10px;
            background: #eff6ff; color: var(--accent);
            display: flex; align-items: center; justify-content: center;
            font-size: 18px; flex-shrink: 0;
        }
        .form-card-header h2 {
            font-family: 'Syne', sans-serif;
            font-size: 18px; font-weight: 700;
            color: var(--ink); letter-spacing: -.015em;
        }
        .form-card-header p { font-size: 13px; color: var(--text-sub); margin-top: 2px; }

        .form-body { padding: 28px 32px; }

        /* Field styles */
        .field-row {
            display: grid; grid-template-columns: 1fr 1fr;
            gap: 16px; margin-bottom: 16px;
        }
        .field-row.full { grid-template-columns: 1fr; }

        .form-group { display: flex; flex-direction: column; gap: 6px; }

        .form-group label {
            font-size: 13px; font-weight: 600; color: var(--ink);
            letter-spacing: .01em;
        }
        .form-group .required { color: var(--accent); margin-left: 2px; }

        .form-group input[type="text"],
        .form-group input[type="email"],
        .form-group input[type="tel"],
        .form-group textarea {
            padding: 12px 14px;
            border: 1.5px solid var(--border);
            border-radius: 10px;
            font-family: 'Outfit', sans-serif;
            font-size: 15px; color: var(--ink);
            background: var(--fog);
            transition: border-color .2s, box-shadow .2s, background .2s;
            outline: none;
            width: 100%;
        }
        .form-group input:focus,
        .form-group textarea:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(37,99,255,.1);
            background: #fff;
        }
        .form-group textarea {
            resize: vertical; min-height: 130px; line-height: 1.6;
        }

        /* File upload */
        .file-upload-area {
            border: 2px dashed var(--border);
            border-radius: 12px;
            padding: 28px 20px;
            text-align: center;
            background: var(--fog);
            cursor: pointer;
            transition: border-color .2s, background .2s;
            position: relative;
        }
        .file-upload-area:hover {
            border-color: var(--accent);
            background: #eff6ff;
        }
        .file-upload-area input[type="file"] {
            position: absolute; inset: 0;
            opacity: 0; cursor: pointer; width: 100%; height: 100%;
        }
        .file-icon { font-size: 28px; margin-bottom: 8px; }
        .file-upload-area .file-label {
            font-size: 14px; font-weight: 600; color: var(--ink); display: block; margin-bottom: 4px;
        }
        .file-upload-area .file-hint {
            font-size: 12px; color: var(--text-sub);
        }

        .form-divider { height: 1px; background: var(--border); margin: 24px 0; }

        /* Submit button */
        .btn-submit {
            display: flex; align-items: center; justify-content: center; gap: 8px;
            width: 100%;
            background: var(--accent); color: #fff;
            font-family: 'Outfit', sans-serif; font-size: 16px; font-weight: 600;
            padding: 15px 24px; border-radius: 12px;
            border: none; cursor: pointer;
            transition: background .2s, transform .2s, box-shadow .2s;
            box-shadow: 0 4px 20px rgba(37,99,255,.28);
            letter-spacing: -.01em;
        }
        .btn-submit:hover {
            background: #1d4ed8;
            transform: translateY(-2px);
            box-shadow: 0 8px 28px rgba(37,99,255,.35);
        }
        .btn-submit .arrow { transition: transform .2s; }
        .btn-submit:hover .arrow { transform: translateX(4px); }

        .form-note {
            text-align: center; margin-top: 14px;
            font-size: 12px; color: var(--text-sub); line-height: 1.6;
        }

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

        @media (max-width: 640px) {
            .top-nav { padding: 12px 16px; }
            .job-hero { padding: 40px 16px 80px; }
            .content-wrap { padding: 0 16px 60px; }
            .field-row { grid-template-columns: 1fr; }
            .form-card-header, .form-body { padding: 20px; }
        }
    </style>
</head>
<body>

    <!-- NAV -->
    <nav class="top-nav">
        <a href="job_details.php?id=<?= $job['id'] ?>" class="back">&#8592; Back to job</a>
        <a href="../landing.php" class="nav-brand">
            <span class="brand-mark">💼</span>
            TalentHub
        </a>
    </nav>

    <!-- HERO -->
    <header class="job-hero">
        <div class="hero-grid"></div>
        <div class="job-hero-inner">
            <div class="hero-breadcrumb">
                <a href="../landing.php">Home</a>
                <span class="sep">›</span>
                <a href="job_listings.php">Jobs</a>
                <span class="sep">›</span>
                <a href="job_details.php?id=<?= $job['id'] ?>"><?= e($job['title']) ?></a>
                <span class="sep">›</span>
                <span>Apply</span>
            </div>
            <div class="hero-eyebrow">✦ Now Accepting Applications</div>
            <h1>Apply for:<br><?= e($job['title']) ?></h1>
            <div class="hero-chips">
                <span class="hero-chip">🏢 <?= e($job['company_name']) ?></span>
                <span class="hero-chip">📍 <?= e($job['location']) ?></span>
                <span class="hero-chip">💼 <?= ucfirst(str_replace('_', ' ', $job['employment_type'])) ?></span>
            </div>
        </div>
    </header>

    <!-- MAIN CONTENT -->
    <main class="content-wrap">

        <?php if ($success): ?>
        <!-- SUCCESS STATE -->
        <div class="success-card">
            <div class="success-icon">✓</div>
            <h2>Application Submitted!</h2>
            <p>Your application for <strong><?= e($job['title']) ?></strong> has been submitted successfully. We'll be in touch soon.</p>
            <a href="job_listings.php" class="btn-back-listings">Browse More Jobs →</a>
        </div>

        <?php else: ?>

        <!-- ERROR ALERT -->
        <?php if ($errors): ?>
        <div class="error-alert">
            <ul>
                <?php foreach ($errors as $e): ?>
                <li><?= e($e) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <!-- APPLICATION FORM — all original fields & names preserved -->
        <div class="form-card">

            <div class="form-card-header">
                <div class="form-step-icon">📝</div>
                <div>
                    <h2>Your Application</h2>
                    <p>Fill in your details below — takes less than 2 minutes</p>
                </div>
            </div>

            <div class="form-body">
                <form method="POST" enctype="multipart/form-data">

                    <div class="field-row">
                        <div class="form-group">
                            <label>Full Name <span class="required">*</span></label>
                            <input type="text" name="name" required
                                   placeholder="e.g. Maria Santos"
                                   value="<?= e($_POST['name'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label>Email Address <span class="required">*</span></label>
                            <input type="email" name="email" required
                                   placeholder="you@email.com"
                                   value="<?= e($_POST['email'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="field-row full" style="margin-bottom:16px;">
                        <div class="form-group">
                            <label>Phone Number</label>
                            <input type="tel" name="phone"
                                   placeholder="e.g. 09XX XXX XXXX"
                                   value="<?= e($_POST['phone'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="form-divider"></div>

                    <div class="field-row full" style="margin-bottom:16px;">
                        <div class="form-group">
                            <label>Resume <span style="color:var(--text-sub);font-weight:400;">(PDF)</span></label>
                            <div class="file-upload-area">
                                <input type="file" name="resume" accept=".pdf">
                                <div class="file-icon">📄</div>
                                <span class="file-label">Click to upload or drag & drop</span>
                                <span class="file-hint">PDF files only · Max 5MB</span>
                            </div>
                        </div>
                    </div>

                    <div class="field-row full">
                        <div class="form-group">
                            <label>Cover Letter</label>
                            <textarea name="cover_letter"
                                      placeholder="Tell us why you're a great fit for this role..."><?= e($_POST['cover_letter'] ?? '') ?></textarea>
                        </div>
                    </div>

                    <div class="form-divider"></div>

                    <button type="submit" class="btn-submit">
                        Submit Application <span class="arrow">→</span>
                    </button>

                    <p class="form-note">
                        By submitting, you agree that your information may be shared with the hiring team.
                    </p>

                </form>
            </div>
        </div>

        <?php endif; ?>

    </main>

    <footer>
        &copy; <?= date('Y') ?> TalentHub &mdash; All rights reserved.
    </footer>

    <script>
        // Show filename when file is picked
        document.querySelector('input[type="file"]')?.addEventListener('change', function () {
            const label = this.closest('.file-upload-area').querySelector('.file-label');
            label.textContent = this.files[0]?.name ?? 'Click to upload or drag & drop';
        });
    </script>

</body>
</html>