<?php
// employee/_auth.php — shared session check for all employee portal pages
require_once '../includes/db.php';

function requireEmployee() {
    if (!isset($_SESSION['emp_id'])) {
        header('Location: login.php');
        exit;
    }
}

function empDB() {
    return getDB();
}

function empId() {
    return (int)$_SESSION['emp_id'];
}

function empName() {
    return $_SESSION['emp_name'] ?? 'Employee';
}

function empNo() {
    return $_SESSION['emp_no'] ?? '';
}

// Unread notification count
function empNotifCount() {
    $db = empDB();
    $id = empId();
    // Use announcements as notifications for HR1
    $r = $db->query("SELECT COUNT(*) as c FROM announcements WHERE (target_audience='all' OR department_id=(SELECT department_id FROM employees WHERE id=$id)) AND (expires_at IS NULL OR expires_at >= CURDATE())");
    return $r ? (int)$r->fetch_assoc()['c'] : 0;
}

function empLayout($title, $active, $content) {
    $name     = empName();
    $initials = strtoupper(substr($name, 0, 1));
    $no       = empNo();
    $dept     = $_SESSION['emp_dept'] ?? '';
    $pos      = $_SESSION['emp_pos'] ?? '';

    $nav = [
        'dashboard'   => ['🏠', 'Dashboard',        'dashboard.php'],
        'profile'     => ['👤', 'My Profile',        'profile.php'],
        'attendance'  => ['🕐', 'Attendance & DTR',  'attendance.php'],
        'leave'       => ['📅', 'Leave Management',  'leave.php'],
        'payroll'     => ['💰', 'Payroll & Payslips', 'payroll.php'],
        'requests'    => ['📋', 'Requests',           'requests.php'],
        'claims'      => ['💼', 'Claims & Reimbursement', 'claims.php'],
        'schedule'    => ['📆', 'Work Schedule',      'schedule.php'],
        'notifications' => ['🔔', 'Notifications',   'notifications.php'],
    ];

    ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($title) ?> — Employee Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=Outfit:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
    --bg:#0d1117;
    --sidebar:#111827;
    --main:#f1f5f9;
    --card:#ffffff;
    --accent:#3b82f6;
    --accent2:#06d6a0;
    --border:#e2e8f0;
    --text:#0f172a;
    --sub:#64748b;
    --sidebar-text:#cbd5e1;
    --sidebar-active:#3b82f6;
    --sidebar-border:rgba(255,255,255,.07);
}
body{font-family:'Outfit',sans-serif;background:var(--main);display:flex;min-height:100vh;}

/* ── SIDEBAR ── */
.sidebar{
    width:240px;min-height:100vh;background:var(--sidebar);
    display:flex;flex-direction:column;position:fixed;top:0;left:0;bottom:0;
    z-index:100;border-right:1px solid var(--sidebar-border);
}
.sb-brand{
    padding:24px 20px 18px;
    border-bottom:1px solid var(--sidebar-border);
}
.sb-brand-row{display:flex;align-items:center;gap:10px;}
.sb-mark{
    width:36px;height:36px;border-radius:10px;
    background:linear-gradient(135deg,var(--accent),var(--accent2));
    display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;
}
.sb-name{font-family:'Syne',sans-serif;font-size:14px;font-weight:800;color:#fff;letter-spacing:-.02em;}
.sb-sub{font-size:10px;color:#475569;letter-spacing:.04em;margin-top:1px;}

.sb-user{
    padding:16px 20px;
    border-bottom:1px solid var(--sidebar-border);
    display:flex;align-items:center;gap:10px;
}
.sb-avatar{
    width:34px;height:34px;border-radius:50%;
    background:linear-gradient(135deg,var(--accent),var(--accent2));
    display:flex;align-items:center;justify-content:center;
    font-size:13px;font-weight:700;color:#fff;flex-shrink:0;
}
.sb-uname{font-size:13px;font-weight:600;color:#e2e8f0;}
.sb-upos{font-size:11px;color:#475569;margin-top:1px;line-height:1.3;}

.sb-nav{flex:1;padding:12px 10px;overflow-y:auto;}
.sb-nav a{
    display:flex;align-items:center;gap:10px;
    padding:9px 12px;border-radius:8px;margin-bottom:2px;
    font-size:13.5px;font-weight:500;color:var(--sidebar-text);
    text-decoration:none;transition:background .15s,color .15s;
}
.sb-nav a:hover{background:rgba(255,255,255,.06);color:#fff;}
.sb-nav a.active{background:rgba(59,130,246,.18);color:var(--sidebar-active);}
.sb-nav a .ico{font-size:16px;flex-shrink:0;width:20px;text-align:center;}

.sb-logout{
    padding:12px 10px;border-top:1px solid var(--sidebar-border);
}
.sb-logout a{
    display:flex;align-items:center;gap:10px;
    padding:9px 12px;border-radius:8px;
    font-size:13.5px;font-weight:500;color:#ef4444;
    text-decoration:none;transition:background .15s;
}
.sb-logout a:hover{background:rgba(239,68,68,.1);}

/* ── MAIN ── */
.main{margin-left:240px;flex:1;display:flex;flex-direction:column;min-height:100vh;}
.topbar{
    background:#fff;border-bottom:1px solid var(--border);
    padding:16px 28px;display:flex;align-items:center;justify-content:space-between;
    position:sticky;top:0;z-index:50;
}
.topbar-title{font-family:'Syne',sans-serif;font-size:18px;font-weight:800;color:var(--text);}
.topbar-right{display:flex;align-items:center;gap:14px;}
.emp-badge{
    background:#eff6ff;border:1px solid #bfdbfe;
    border-radius:99px;padding:5px 12px;
    font-size:12px;font-weight:600;color:#1d4ed8;
}

.page-body{padding:28px;flex:1;}

/* Cards */
.card{background:var(--card);border:1px solid var(--border);border-radius:14px;margin-bottom:20px;}
.card-hd{padding:18px 22px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;}
.card-hd h3{font-family:'Syne',sans-serif;font-size:15px;font-weight:700;color:var(--text);}
.card-bd{padding:20px 22px;}

/* Stat grid */
.stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px;margin-bottom:20px;}
.stat-card{
    background:var(--card);border:1px solid var(--border);border-radius:14px;
    padding:20px;display:flex;flex-direction:column;gap:4px;
    position:relative;overflow:hidden;
}
.stat-card::before{
    content:'';position:absolute;top:0;left:0;right:0;height:3px;
    background:linear-gradient(90deg,var(--accent),var(--accent2));
    opacity:0;transition:opacity .25s;
}
.stat-card:hover::before{opacity:1;}
.stat-ico{font-size:24px;margin-bottom:8px;}
.stat-val{font-family:'Syne',sans-serif;font-size:26px;font-weight:800;color:var(--text);letter-spacing:-.02em;}
.stat-lbl{font-size:12px;font-weight:500;color:var(--sub);}

/* Table */
.tbl{width:100%;border-collapse:collapse;font-size:13.5px;}
.tbl th{padding:10px 14px;text-align:left;font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--sub);border-bottom:1.5px solid var(--border);}
.tbl td{padding:11px 14px;border-bottom:1px solid #f1f5f9;color:var(--text);}
.tbl tr:last-child td{border-bottom:none;}
.tbl tr:hover td{background:#f8fafc;}

/* Badge */
.badge{display:inline-flex;align-items:center;padding:3px 9px;border-radius:99px;font-size:11.5px;font-weight:600;}
.badge-green{background:#dcfce7;color:#15803d;}
.badge-blue{background:#dbeafe;color:#1d4ed8;}
.badge-yellow{background:#fef9c3;color:#a16207;}
.badge-red{background:#fee2e2;color:#dc2626;}
.badge-gray{background:#f1f5f9;color:#64748b;}

/* Forms */
.form-group{margin-bottom:16px;}
.form-group label{display:block;font-size:11.5px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--sub);margin-bottom:6px;}
.form-group input,.form-group select,.form-group textarea{
    width:100%;padding:10px 13px;
    border:1.5px solid var(--border);border-radius:9px;
    font-family:'Outfit',sans-serif;font-size:14px;color:var(--text);
    background:#f8fafc;outline:none;
    transition:border-color .2s,box-shadow .2s;
}
.form-group input:focus,.form-group select:focus,.form-group textarea:focus{
    border-color:var(--accent);background:#fff;box-shadow:0 0 0 3px rgba(59,130,246,.1);
}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:16px;}
.btn{
    display:inline-flex;align-items:center;gap:7px;
    padding:9px 18px;border-radius:9px;border:none;cursor:pointer;
    font-family:'Outfit',sans-serif;font-size:13.5px;font-weight:600;
    transition:background .2s,transform .15s;text-decoration:none;
}
.btn-primary{background:var(--accent);color:#fff;box-shadow:0 2px 8px rgba(59,130,246,.25);}
.btn-primary:hover{background:#2563eb;transform:translateY(-1px);}
.btn-outline{background:transparent;color:var(--text);border:1.5px solid var(--border);}
.btn-outline:hover{background:#f1f5f9;}
.btn-sm{padding:6px 13px;font-size:12.5px;}

/* Alert */
.alert{padding:12px 16px;border-radius:10px;font-size:13px;margin-bottom:18px;display:flex;gap:9px;align-items:flex-start;}
.alert-info{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;}
.alert-success{background:#f0fdf4;border:1px solid #bbf7d0;color:#15803d;}
.alert-warn{background:#fffbeb;border:1px solid #fde68a;color:#92400e;}

/* Empty state */
.empty{text-align:center;padding:48px 24px;color:var(--sub);}
.empty-ico{font-size:40px;margin-bottom:12px;}
.empty h4{font-size:16px;font-weight:600;color:var(--text);margin-bottom:6px;}
.empty p{font-size:13.5px;}

@media(max-width:768px){
    .sidebar{transform:translateX(-100%);}
    .main{margin-left:0;}
    .form-row{grid-template-columns:1fr;}
    .stat-grid{grid-template-columns:1fr 1fr;}
}
</style>
</head>
<body>

<aside class="sidebar">
    <div class="sb-brand">
        <div class="sb-brand-row">
            <div class="sb-mark">👤</div>
            <div>
                <div class="sb-name">Employee Portal</div>
                <div class="sb-sub">Hotel &amp; Restaurant</div>
            </div>
        </div>
    </div>

    <div class="sb-user">
        <div class="sb-avatar"><?= $initials ?></div>
        <div>
            <div class="sb-uname"><?= htmlspecialchars($name) ?></div>
            <div class="sb-upos"><?= htmlspecialchars($pos ?: $dept) ?></div>
        </div>
    </div>

    <nav class="sb-nav">
        <?php foreach ($nav as $key => [$ico, $label, $href]): ?>
        <a href="<?= $href ?>" class="<?= $active === $key ? 'active' : '' ?>">
            <span class="ico"><?= $ico ?></span>
            <span><?= $label ?></span>
        </a>
        <?php endforeach; ?>
    </nav>

    <div class="sb-logout">
        <a href="login.php?logout=1">
            <span class="ico">🚪</span>
            <span>Sign Out</span>
        </a>
    </div>
</aside>

<div class="main">
    <div class="topbar">
        <div class="topbar-title"><?= htmlspecialchars($title) ?></div>
        <div class="topbar-right">
            <span class="emp-badge"><?= htmlspecialchars($no) ?></span>
        </div>
    </div>
    <div class="page-body">
        <?= $content ?>
    </div>
</div>

</body>
</html>
<?php
    return ob_get_clean();
}
?>
