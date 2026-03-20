<?php
require_once 'includes/db.php';

// Logout
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: login.php');
    exit;
}

// Build base URL for redirects
function getBaseURL(): string {
    $proto  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $parts  = explode('/', trim($_SERVER['SCRIPT_NAME'] ?? '', '/'));
    $idx    = array_search('HRSystem', $parts);
    return ($idx !== false)
        ? $proto . '://' . $host . '/' . implode('/', array_slice($parts, 0, $idx + 1))
        : $proto . '://' . $host;
}

// Shared PDO — HR2, HR3, HR4 all live in hr_system
function getSharedDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO("mysql:host=localhost;dbname=hr_system;charset=utf8mb4", 'root', '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) { return null; }
    }
    return $pdo;
}
// Aliases
function getHR2DB() { return getSharedDB(); }
function getHR3DB() { return getSharedDB(); }
function getHR4DB() { return getSharedDB(); }

$error   = '';
$success = '';

// ── UNIFIED AUTO-DETECT LOGIN ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';
    $base       = getBaseURL();

    // ── Try HR1 (users table WHERE system='hr1') ──────────────────────────
    $db   = getDB();
    $stmt = $db->prepare("SELECT * FROM users WHERE username = ? AND system = 'hr1' AND is_active = 1 LIMIT 1");
    $stmt->bind_param('s', $identifier);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    if ($user && password_verify($password, $user['password'])) {
        session_regenerate_id(true);
        $_SESSION['user_id']   = $user['id'];
        $_SESSION['user_name'] = $user['full_name'];
        $_SESSION['user_role'] = $user['role'];
        try { $db->query("UPDATE users SET last_login = NOW() WHERE id = {$user['id']}"); } catch (Exception $e) {}
        header('Location: index.php');
        exit;
    }

    // ── Try HR2 (hr2_admins table) ────────────────────────────────────────
    $pdo = getSharedDB();
    if ($pdo) {
        $stmt = $pdo->prepare("SELECT * FROM hr2_admins WHERE (email = ? OR username = ?) AND is_active = 1 LIMIT 1");
        $stmt->execute([$identifier, $identifier]);
        $admin = $stmt->fetch();
        if ($admin) {
            $valid = false;
            if (password_verify($password, $admin['password'])) {
                $valid = true;
            } elseif ($admin['password'] === $password) {
                $valid = true;
                $pdo->prepare("UPDATE hr2_admins SET password = ? WHERE id = ?")
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
            }
            if ($valid) {
                session_regenerate_id(true);
                $pdo->prepare("UPDATE hr2_admins SET last_login = NOW() WHERE id = ?")->execute([$admin['id']]);
                $_SESSION['hr2_admin_id'] = $admin['id'];
                $_SESSION['hr2_role']     = $admin['role'];
                $_SESSION['hr2_name']     = $admin['full_name'];
                $_SESSION['hr2_is_admin'] = true;
                header('Location: ' . $base . '/hr2/dashboard.php');
                exit;
            }
        }
    }

    // ── Try HR3 (users table WHERE system='hr3') ──────────────────────────
    if ($pdo) {
        $stmt = $pdo->prepare(
            "SELECT u.*,
                    CONCAT(COALESCE(e.first_name,''), ' ', COALESCE(e.last_name,'')) AS full_name,
                    e.avatar_color
             FROM users u
             LEFT JOIN employees e ON u.employee_id = e.id
             WHERE u.username = ? AND u.system = 'hr3' AND u.is_active = 1
             LIMIT 1"
        );
        $stmt->execute([$identifier]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $_SESSION['hr3_user_id']      = $user['id'];
            $_SESSION['hr3_employee_id']  = $user['employee_id'] ?? 0;
            $_SESSION['hr3_user_name']    = trim($user['full_name']) ?: $user['username'];
            $_SESSION['hr3_role']         = $user['role'];
            $_SESSION['hr3_avatar_color'] = $user['avatar_color'] ?? '#6366f1';
            try { $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]); } catch (Exception $e) {}
            header('Location: ' . $base . '/hr3/modules/dashboard.php');
            exit;
        }
    }

    // ── Try HR4 (hr_users table) ──────────────────────────────────────────
    if ($pdo) {
        $stmt = $pdo->prepare("SELECT * FROM hr_users WHERE username = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$identifier]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $pdo->prepare("UPDATE hr_users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
            $_SESSION['hr4_user_id']   = $user['id'];
            $_SESSION['hr4_username']  = $user['username'];
            $_SESSION['hr4_full_name'] = $user['full_name'];
            $_SESSION['hr4_role']      = $user['role'];
            header('Location: ' . $base . '/hr4/modules/dashboard.php');
            exit;
        }
    }

    // Nothing matched
    $error = 'Invalid credentials. Please check your username and password.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>HR Portal Login | HRBSIT-32021</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,600;1,300;1,400;1,600&family=Cinzel:wght@400;500;600&family=DM+Sans:wght@300;400;500&display=swap" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

:root {
    --navy-deep:  #050c1a;
    --navy-mid:   #0b1629;
    --navy-card:  #0d1c35;
    --navy-hover: #112040;
    --gold:       #c9a84c;
    --gold-light: #e8c97a;
    --gold-pale:  rgba(201,168,76,.12);
    --text-main:  #f0ece3;
    --text-sub:   rgba(240,236,227,.52);
    --text-muted: rgba(240,236,227,.30);
    --border:     rgba(201,168,76,.16);
    --border-s:   rgba(255,255,255,.07);
}

html, body { height: 100%; }

body {
    font-family: 'DM Sans', sans-serif;
    min-height: 100vh;
    background: var(--navy-deep);
    display: flex; align-items: center; justify-content: center;
    padding: 24px;
    overflow-x: hidden;
}

/* noise */
body::before {
    content: '';
    position: fixed; inset: 0; z-index: 0; pointer-events: none;
    background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)' opacity='0.04'/%3E%3C/svg%3E");
    opacity: .4;
}

/* ambient glow */
body::after {
    content: '';
    position: fixed; z-index: 0; pointer-events: none;
    width: 700px; height: 400px;
    top: -100px; left: 50%; transform: translateX(-50%);
    background: radial-gradient(ellipse, rgba(201,168,76,.06) 0%, transparent 70%);
}

/* diagonal lines */
.bg-lines {
    position: fixed; inset: 0; z-index: 0; pointer-events: none;
    background-image:
        linear-gradient(135deg, rgba(201,168,76,.02) 1px, transparent 1px),
        linear-gradient(225deg, rgba(201,168,76,.02) 1px, transparent 1px);
    background-size: 80px 80px;
}

/* ── CARD WRAPPER ── */
.wrap {
    position: relative; z-index: 1;
    display: flex;
    width: 980px; max-width: 97vw;
    min-height: 580px;
    border-radius: 18px; overflow: hidden;
    border: 1px solid var(--border-s);
    box-shadow: 0 40px 100px rgba(0,0,0,.6), 0 0 0 1px rgba(201,168,76,.05);
    animation: fadeUp .7s cubic-bezier(.22,1,.36,1) both;
}

@keyframes fadeUp {
    from { opacity: 0; transform: translateY(28px); }
    to   { opacity: 1; transform: translateY(0); }
}

/* ── LEFT PANEL ── */
.left {
    flex: 1;
    position: relative; overflow: hidden;
    padding: 52px 44px;
    display: flex; flex-direction: column; justify-content: space-between;
    transition: background .5s ease;
}

/* Backgrounds per system */
.left.s-hr1 {
    background:
        radial-gradient(ellipse 80% 60% at 15% 20%, #0e2248 0%, transparent 55%),
        radial-gradient(ellipse 55% 70% at 85% 90%, #071530 0%, transparent 50%),
        var(--navy-deep);
}
.left.s-hr2 {
    background:
        radial-gradient(ellipse 80% 60% at 10% 20%, #1a2b4a 0%, transparent 60%),
        radial-gradient(ellipse 55% 70% at 90% 90%, #0d1e38 0%, transparent 55%),
        #061020;
}
.left.s-hr3 {
    background:
        radial-gradient(ellipse 80% 60% at 15% 20%, #140c2e 0%, transparent 55%),
        radial-gradient(ellipse 55% 70% at 85% 90%, #0c0820 0%, transparent 50%),
        #07040f;
}
.left.s-hr4 {
    background:
        radial-gradient(ellipse 80% 60% at 15% 20%, #042818 0%, transparent 55%),
        radial-gradient(ellipse 55% 70% at 85% 90%, #021a10 0%, transparent 50%),
        #020d08;
}

/* left grid lines */
.left::before {
    content: '';
    position: absolute; inset: 0; pointer-events: none;
    background-image:
        linear-gradient(135deg, rgba(201,168,76,.025) 1px, transparent 1px),
        linear-gradient(225deg, rgba(201,168,76,.025) 1px, transparent 1px);
    background-size: 70px 70px; opacity: .7;
}
/* left orb */
.left::after {
    content: '';
    position: absolute; z-index: 0; pointer-events: none;
    width: 340px; height: 340px;
    top: -80px; right: -80px; border-radius: 50%;
    background: radial-gradient(circle, rgba(201,168,76,.06) 0%, transparent 70%);
}

.left-inner { position: relative; z-index: 1; display: flex; flex-direction: column; height: 100%; justify-content: space-between; }

/* Brand */
.l-brand {
    display: flex; align-items: center; gap: 12px;
    margin-bottom: 44px;
}
.l-logo {
    width: 38px; height: 38px;
    border: 1.5px solid var(--gold); border-radius: 7px;
    display: flex; align-items: center; justify-content: center;
    color: var(--gold); font-size: 16px; flex-shrink: 0;
}
.l-brand-name {
    font-family: 'Cinzel', serif; font-size: 14px; font-weight: 600;
    color: var(--text-main); letter-spacing: .13em;
}
.l-brand-name span { color: var(--gold); }
.l-brand-sub {
    font-size: 10px; color: var(--text-muted);
    letter-spacing: .1em; margin-top: 1px;
}

/* System badge */
.l-badge {
    display: inline-flex; align-items: center; gap: 8px;
    margin-bottom: 20px;
}
.l-badge-dot {
    width: 6px; height: 6px; border-radius: 50%;
    background: var(--gold); flex-shrink: 0;
    box-shadow: 0 0 8px rgba(201,168,76,.5);
}
.l-badge-text {
    font-family: 'Cinzel', serif; font-size: 9px; letter-spacing: .26em;
    color: var(--gold); text-transform: uppercase;
}

/* Heading */
.l-heading {
    font-family: 'Cormorant Garamond', serif;
    font-size: clamp(28px, 2.8vw, 40px);
    font-weight: 300; line-height: 1.1; letter-spacing: -.01em;
    color: var(--text-main); margin-bottom: 14px;
}
.l-heading strong { font-weight: 600; display: block; }
.l-heading em { font-style: italic; color: var(--gold-light); }

.l-rule {
    width: 48px; height: 1px; margin-bottom: 16px;
    background: linear-gradient(90deg, var(--gold), transparent);
}

.l-desc {
    font-size: 13px; color: var(--text-sub);
    line-height: 1.75; font-weight: 300; max-width: 280px;
    margin-bottom: 32px;
}

/* Module list */
.l-modules { list-style: none; display: flex; flex-direction: column; gap: 10px; }
.l-modules li {
    display: flex; align-items: center; gap: 12px;
    font-size: 13px; color: var(--text-sub); font-weight: 300; letter-spacing: .01em;
}
.l-mod-ico {
    width: 28px; height: 28px; border-radius: 6px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 13px;
    background: rgba(201,168,76,.08); border: 1px solid rgba(201,168,76,.18);
}

/* Footer text */
.l-foot {
    font-family: 'Cinzel', serif; font-size: 9px;
    letter-spacing: .2em; color: var(--text-muted);
    text-transform: uppercase; margin-top: 36px;
}

/* ── RIGHT PANEL ── */
.right {
    width: 420px; flex-shrink: 0;
    background: var(--navy-card);
    border-left: 1px solid var(--border-s);
    padding: 48px 40px;
    display: flex; flex-direction: column; justify-content: center;
}

/* Eyebrow */
.r-eyebrow {
    display: flex; align-items: center; gap: 10px; margin-bottom: 28px;
}
.r-eyebrow-line { width: 28px; height: 1px; background: var(--gold); opacity: .6; }
.r-eyebrow-text {
    font-family: 'Cinzel', serif; font-size: 9px; letter-spacing: .26em;
    color: var(--gold); text-transform: uppercase;
}

/* Title */
.r-title {
    font-family: 'Cormorant Garamond', serif;
    font-size: 34px; font-weight: 600; letter-spacing: -.02em;
    color: var(--text-main); line-height: 1.1; margin-bottom: 6px;
}
.r-sub {
    font-size: 13px; color: var(--text-sub); font-weight: 300;
    margin-bottom: 32px; letter-spacing: .01em;
}

/* Auto-detect note */
.r-note {
    display: flex; align-items: flex-start; gap: 10px;
    background: var(--gold-pale);
    border: 1px solid var(--border);
    border-radius: 6px; padding: 11px 14px;
    margin-bottom: 24px;
    font-size: 12px; color: var(--text-sub); line-height: 1.6;
}
.r-note-ico { font-size: 14px; flex-shrink: 0; margin-top: 1px; }
.r-note strong { color: var(--gold); font-weight: 500; }

/* Error */
.err {
    display: flex; align-items: center; gap: 8px;
    background: rgba(220,38,38,.08); border: 1px solid rgba(220,38,38,.25);
    border-radius: 6px; padding: 11px 14px; margin-bottom: 20px;
    font-size: 13px; color: #fca5a5; letter-spacing: .01em;
    animation: shake .3s ease;
}
@keyframes shake {
    0%,100%{transform:translateX(0)} 25%,75%{transform:translateX(-4px)} 50%{transform:translateX(4px)}
}

/* Form */
.fg { margin-bottom: 16px; }
.fg label {
    display: block; font-family: 'Cinzel', serif;
    font-size: 9px; font-weight: 500; letter-spacing: .2em;
    color: var(--text-muted); text-transform: uppercase; margin-bottom: 8px;
}
.fg input {
    width: 100%;
    padding: 12px 15px;
    border: 1px solid var(--border-s); border-radius: 6px;
    font-family: 'DM Sans', sans-serif; font-size: 14px;
    color: var(--text-main); background: rgba(255,255,255,.04);
    outline: none; letter-spacing: .01em;
    transition: border-color .2s, box-shadow .2s, background .2s;
}
.fg input::placeholder { color: var(--text-muted); }
.fg input:focus {
    border-color: var(--border);
    background: rgba(255,255,255,.07);
    box-shadow: 0 0 0 3px rgba(201,168,76,.08);
}

/* Submit */
.btn-go {
    width: 100%; padding: 13px;
    background: var(--gold); color: var(--navy-deep);
    border: none; border-radius: 6px; cursor: pointer;
    font-family: 'Cinzel', serif; font-size: 11px; font-weight: 600;
    letter-spacing: .14em; text-transform: uppercase;
    transition: background .2s, transform .15s, box-shadow .2s;
    box-shadow: 0 4px 20px rgba(201,168,76,.22);
    margin-top: 6px;
    display: flex; align-items: center; justify-content: center; gap: 10px;
}
.btn-go:hover {
    background: var(--gold-light);
    transform: translateY(-1px);
    box-shadow: 0 8px 28px rgba(201,168,76,.32);
}
.btn-go .arr { font-size: 13px; transition: transform .2s; }
.btn-go:hover .arr { transform: translateX(4px); }

/* Divider */
.r-divider {
    display: flex; align-items: center; gap: 12px;
    margin: 22px 0;
}
.r-divider span { flex: 1; height: 1px; background: var(--border-s); }
.r-divider em { font-size: 10px; color: var(--text-muted); font-style: normal; letter-spacing: .1em; }

/* System hints */
.hints { display: flex; flex-direction: column; gap: 7px; }
.hint-row {
    display: flex; align-items: center; gap: 10px;
    padding: 9px 12px; border-radius: 5px;
    border: 1px solid var(--border-s);
    background: rgba(255,255,255,.02);
    font-size: 11.5px;
}
.hint-badge {
    font-family: 'Cinzel', serif; font-size: 8.5px; font-weight: 600;
    letter-spacing: .12em; padding: 3px 8px; border-radius: 3px;
    flex-shrink: 0; text-transform: uppercase;
}
.hb-hr1 { background: rgba(37,99,255,.15); color: #60a5fa; border: 1px solid rgba(37,99,255,.25); }
.hb-hr2 { background: rgba(201,168,76,.12); color: var(--gold); border: 1px solid var(--border); }
.hb-hr3 { background: rgba(139,92,246,.15); color: #c4b5fd; border: 1px solid rgba(139,92,246,.25); }
.hb-hr4 { background: rgba(16,185,129,.12); color: #6ee7b7; border: 1px solid rgba(16,185,129,.2); }
.hint-text { color: var(--text-sub); font-weight: 300; }
.hint-text code {
    font-family: 'Courier New', monospace; font-size: 11px;
    background: rgba(255,255,255,.06); padding: 1px 5px; border-radius: 3px;
    color: var(--text-main);
}

/* Employee link */
.emp-link {
    display: flex; align-items: center; justify-content: center; gap: 8px;
    margin-top: 16px; padding: 11px;
    border: 1px dashed rgba(255,255,255,.1); border-radius: 6px;
    font-size: 12px; color: var(--text-muted); text-decoration: none;
    letter-spacing: .03em;
    transition: border-color .2s, color .2s, background .2s;
}
.emp-link:hover { border-color: var(--border); color: var(--text-sub); background: var(--gold-pale); }

@media (max-width: 700px) {
    .left { display: none; }
    .right { width: 100%; padding: 36px 24px; border-left: none; }
    .wrap { border-radius: 14px; }
    body { padding: 16px; }
}
</style>
</head>
<body>

<div class="bg-lines"></div>

<div class="wrap" id="mainWrap">

    <!-- ── LEFT PANEL ── -->
    <div class="left s-hr1" id="leftPanel">
        <div class="left-inner" id="leftInner">
            <!-- content injected by JS -->
        </div>
    </div>

    <!-- ── RIGHT PANEL ── -->
    <div class="right">

        <div class="r-eyebrow">
            <span class="r-eyebrow-line"></span>
            <span class="r-eyebrow-text">HR Portal Access</span>
            <span class="r-eyebrow-line"></span>
        </div>

        <div class="r-title">Welcome Back</div>
        <p class="r-sub">Sign in to your HR account to continue</p>

        <!-- Auto-detect notice -->
        <div class="r-note">
            <span class="r-note-ico">✦</span>
            <span>Enter your credentials and the system will <strong>automatically detect</strong> which HR portal you belong to — HR1, HR2, HR3, or HR4.</span>
        </div>

        <?php if ($error): ?>
        <div class="err">
            <span>⚠</span>
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
        <?php endif; ?>

        <form method="POST" id="loginForm">
            <div class="fg">
                <label>Username or Email</label>
                <input type="text" name="identifier" required
                       placeholder="Enter your username or email"
                       value="<?= htmlspecialchars($_POST['identifier'] ?? '') ?>"
                       id="identifierInput"
                       autocomplete="username">
            </div>
            <div class="fg">
                <label>Password</label>
                <input type="password" name="password" required
                       placeholder="Enter your password"
                       autocomplete="current-password">
            </div>
            <button type="submit" class="btn-go">
                Sign In <span class="arr">&#x2192;</span>
            </button>
        </form>

        <div class="r-divider">
            <span></span>
            <em>Demo Credentials</em>
            <span></span>
        </div>

        <div class="hints">
            <div class="hint-row">
                <span class="hint-badge hb-hr1">HR1</span>
                <span class="hint-text"><code>admin</code> / <code>hr_manager</code> / <code>supervisor1</code> — pass: <code>password</code></span>
            </div>
            <div class="hint-row">
                <span class="hint-badge hb-hr2">HR2</span>
                <span class="hint-text"><code>admin@hr2.com</code> or <code>hr2admin</code> / <code>hr2admin2</code> — pass: <code>password</code></span>
            </div>
            <div class="hint-row">
                <span class="hint-badge hb-hr3">HR3</span>
                <span class="hint-text"><code>hr3admin</code> / <code>hr3admin2</code> — pass: <code>password</code></span>
            </div>
            <div class="hint-row">
                <span class="hint-badge hb-hr4">HR4</span>
                <span class="hint-text"><code>admin</code> / <code>hr4admin2</code> / <code>hr_manager</code> / <code>hr_staff</code> — pass: <code>password</code></span>
            </div>
        </div>

        <a href="employee/login.php" class="emp-link">
            <span>👤</span> Employee? Sign in to the Employee Portal &rarr;
        </a>

    </div>
</div>

<script>
// ── LEFT PANEL CONTENT PER SYSTEM ────────────────────────────────────────────
var systems = {
    hr1: {
        cls:   's-hr1',
        badge: 'Talent Acquisition',
        title: '<strong>Workforce</strong> &amp; <em>Hiring</em>',
        desc:  'Streamline hiring, onboarding, and performance tracking in one unified platform.',
        mods:  ['📋 Applicant Management','🔍 Recruitment Management','🚀 New Hire Onboarding','📊 Performance Management','🏆 Social Recognition'],
        foot:  'Hotel &amp; Restaurant · HR1 v1.0'
    },
    hr2: {
        cls:   's-hr2',
        badge: 'Talent Development',
        title: '<strong>Learning &amp; Growth</strong> <em>Platform</em>',
        desc:  'Manage competencies, learning, training programmes, and succession planning.',
        mods:  ['🎯 Competency Management','📚 Learning Management','🏋️ Training Management','🪜 Succession Planning','👤 Employee Self-Service'],
        foot:  'Hotel &amp; Restaurant · HR2 v1.0'
    },
    hr3: {
        cls:   's-hr3',
        badge: 'Workforce Operations',
        title: '<strong>Attendance &amp;</strong> <em>Leave System</em>',
        desc:  'Manage time &amp; attendance, leave requests, timesheets, claims, and payroll data.',
        mods:  ['📅 Attendance &amp; QR Scanning','🕐 Timesheet Management','🌴 Leave Management','💰 Claims &amp; Reimbursements','📊 Payroll Integration'],
        foot:  'Workforce Management · HR3 v1.0'
    },
    hr4: {
        cls:   's-hr4',
        badge: 'Human Capital Intelligence',
        title: '<strong>Payroll &amp; Benefits</strong> <em>Analytics</em>',
        desc:  'Full-cycle HCM — manage employees, automate payroll, plan compensation, and gain real-time HR insights.',
        mods:  ['👥 Core HR &amp; Employee Records','💰 Payroll Management','📈 Compensation Planning','🏥 HMO &amp; Benefits Admin','📊 Real-time HR Analytics'],
        foot:  'Human Capital Intelligence · HR4 v1.0'
    }
};

var currentSys = 'hr1';
var cycleTimer  = null;

function renderLeft(sys) {
    var d = systems[sys];
    var modsHtml = d.mods.map(function(m) {
        return '<li><span class="l-mod-ico">' + m.split(' ')[0] + '</span>' + m.substring(m.indexOf(' ')+1) + '</li>';
    }).join('');

    document.getElementById('leftInner').innerHTML =
        '<div>' +
        '  <div class="l-brand">' +
        '    <div class="l-logo">&#x25A6;</div>' +
        '    <div>' +
        '      <div class="l-brand-name">HR<span>BSIT</span>-32021</div>' +
        '      <div class="l-brand-sub">Integrated HR Platform</div>' +
        '    </div>' +
        '  </div>' +
        '  <div class="l-badge"><span class="l-badge-dot"></span><span class="l-badge-text">' + d.badge + '</span></div>' +
        '  <h2 class="l-heading">' + d.title + '</h2>' +
        '  <div class="l-rule"></div>' +
        '  <p class="l-desc">' + d.desc + '</p>' +
        '  <ul class="l-modules">' + modsHtml + '</ul>' +
        '</div>' +
        '<div class="l-foot">' + d.foot + '</div>';

    document.getElementById('leftPanel').className = 'left ' + d.cls;
    currentSys = sys;
}

// Auto-cycle left panel based on what user types
var sysOrder = ['hr1','hr2','hr3','hr4'];
var cycleIdx = 0;

function startCycle() {
    stopCycle();
    cycleTimer = setInterval(function() {
        cycleIdx = (cycleIdx + 1) % sysOrder.length;
        renderLeft(sysOrder[cycleIdx]);
    }, 3500);
}

function stopCycle() {
    if (cycleTimer) { clearInterval(cycleTimer); cycleTimer = null; }
}

// When user types, try to hint which system it might be
document.addEventListener('DOMContentLoaded', function() {
    renderLeft('hr1');
    startCycle();

    var inp = document.getElementById('identifierInput');
    inp.addEventListener('focus', function() { stopCycle(); });
    inp.addEventListener('blur', function() {
        if (!inp.value.trim()) startCycle();
    });
    inp.addEventListener('input', function() {
        stopCycle();
        var val = inp.value.toLowerCase().trim();
        // Simple heuristic hints
        if (val.indexOf('@') !== -1) {
            renderLeft('hr2'); // email → likely HR2
        } else if (val.indexOf('hr2') !== -1) {
            renderLeft('hr2');
        } else if (val.indexOf('hr3') !== -1 || val.indexOf('workforce') !== -1) {
            renderLeft('hr3');
        } else if (val.indexOf('hr4') !== -1 || val.indexOf('payroll') !== -1) {
            renderLeft('hr4');
        } else if (val.length > 0) {
            renderLeft('hr1'); // default hint
        } else {
            startCycle();
        }
    });
});
</script>

</body>
</html>