<?php
require_once '../includes/db.php';

// Prefill login from query params (used by onboarding credential helper)
$prefill_username = trim($_GET['u'] ?? '');
$prefill_password = $_GET['p'] ?? '';
$auto_submit = isset($_GET['auto']) && $_GET['auto'] === '1' && $prefill_username !== '' && $prefill_password !== '';

if (isset($_GET['logout'])) {
    unset($_SESSION['emp_id'], $_SESSION['emp_name'], $_SESSION['emp_no'], $_SESSION['emp_dept']);
    header('Location: login.php');
    exit;
}

if (isset($_SESSION['emp_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? $prefill_username);
    $password = $_POST['password'] ?? $prefill_password;
    $db = getDB();

    $stmt = $db->prepare("
        SELECT ea.*, e.first_name, e.last_name, e.employee_no, e.position, e.department_id, d.dept_name
        FROM employee_accounts ea
        JOIN employees e ON e.id = ea.employee_id
        LEFT JOIN departments d ON d.id = e.department_id
        WHERE ea.username = ? AND ea.is_active = 1
    ");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $acc = $stmt->get_result()->fetch_assoc();

    if ($acc && password_verify($password, $acc['password'])) {
        $_SESSION['emp_id']   = $acc['employee_id'];
        $_SESSION['emp_name'] = $acc['first_name'] . ' ' . $acc['last_name'];
        $_SESSION['emp_no']   = $acc['employee_no'];
        $_SESSION['emp_dept'] = $acc['dept_name'] ?? '';
        $_SESSION['emp_pos']  = $acc['position'] ?? '';
        $_SESSION['emp_acc_id'] = $acc['id'];
        $_SESSION['emp_must_change'] = $acc['must_change_password'];

        // Update last login
        $db->query("UPDATE employee_accounts SET last_login=NOW() WHERE id={$acc['id']}");

        if ($acc['must_change_password']) {
            header('Location: change_password.php');
        } else {
            header('Location: dashboard.php');
        }
        exit;
    } else {
        $error = 'Invalid username or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Employee Portal — Sign In</title>
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=Outfit:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
    --bg:#0a0f1e;
    --card:#111827;
    --border:rgba(255,255,255,.08);
    --accent:#3b82f6;
    --accent2:#06d6a0;
    --text:#f1f5f9;
    --sub:#94a3b8;
    --input-bg:#1e293b;
}
body{
    font-family:'Outfit',sans-serif;
    background:var(--bg);
    min-height:100vh;
    display:flex;align-items:center;justify-content:center;
    padding:24px;
    background-image:
        radial-gradient(ellipse 70% 60% at 10% 0%, rgba(59,130,246,.18) 0%, transparent 55%),
        radial-gradient(ellipse 50% 40% at 90% 100%, rgba(6,214,160,.12) 0%, transparent 50%);
}
.wrap{
    width:100%;max-width:460px;
    animation:fadeUp .5s ease both;
}
@keyframes fadeUp{from{opacity:0;transform:translateY(18px)}to{opacity:1;transform:translateY(0)}}

/* top brand */
.brand{display:flex;align-items:center;gap:10px;margin-bottom:32px;justify-content:center;}
.brand-mark{
    width:42px;height:42px;border-radius:12px;
    background:linear-gradient(135deg,var(--accent),var(--accent2));
    display:flex;align-items:center;justify-content:center;font-size:20px;
}
.brand-name{font-family:'Syne',sans-serif;font-size:19px;font-weight:800;color:var(--text);letter-spacing:-.02em;}
.brand-sub{font-size:11px;color:var(--sub);display:block;letter-spacing:.04em;}

/* card */
.card{
    background:var(--card);
    border:1px solid var(--border);
    border-radius:20px;
    padding:40px 36px;
    box-shadow:0 24px 80px rgba(0,0,0,.5);
}
.card-head{margin-bottom:28px;}
.card-head h2{font-family:'Syne',sans-serif;font-size:26px;font-weight:800;color:var(--text);margin-bottom:4px;letter-spacing:-.025em;}
.card-head p{font-size:13.5px;color:var(--sub);}

.error-box{
    background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.35);
    border-radius:10px;padding:11px 14px;margin-bottom:18px;
    font-size:13px;font-weight:500;color:#fca5a5;
    display:flex;align-items:center;gap:8px;
    animation:shake .3s ease;
}
@keyframes shake{0%,100%{transform:translateX(0)}25%,75%{transform:translateX(-4px)}50%{transform:translateX(4px)}}

.form-group{margin-bottom:18px;}
.form-group label{display:block;font-size:11.5px;font-weight:600;letter-spacing:.07em;text-transform:uppercase;color:var(--sub);margin-bottom:7px;}
.form-group input{
    width:100%;padding:12px 15px;
    background:var(--input-bg);
    border:1.5px solid var(--border);
    border-radius:10px;
    font-family:'Outfit',sans-serif;font-size:14.5px;color:var(--text);
    outline:none;transition:border-color .2s,box-shadow .2s;
}
.form-group input::placeholder{color:#475569;}
.form-group input:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(59,130,246,.15);}

.btn-login{
    width:100%;padding:13px;
    background:linear-gradient(135deg,var(--accent),#2563eb);
    color:#fff;border:none;border-radius:10px;cursor:pointer;
    font-family:'Outfit',sans-serif;font-size:15px;font-weight:600;
    transition:opacity .2s,transform .15s;
    box-shadow:0 4px 16px rgba(59,130,246,.3);
    margin-top:4px;
}
.btn-login:hover{opacity:.9;transform:translateY(-1px);}

.back-link{display:block;text-align:center;margin-top:20px;font-size:13px;color:var(--sub);text-decoration:none;transition:color .2s;}
.back-link:hover{color:var(--text);}

.cred-hint{
    margin-top:20px;padding:12px 14px;
    background:rgba(59,130,246,.08);border:1px solid rgba(59,130,246,.2);
    border-radius:10px;font-size:12px;color:#93c5fd;line-height:1.75;
}
.cred-hint strong{display:block;font-size:10.5px;letter-spacing:.07em;text-transform:uppercase;margin-bottom:3px;color:var(--accent);}
code{background:rgba(59,130,246,.15);border-radius:4px;padding:1px 5px;font-size:11.5px;}
</style>
</head>
<body>
<div class="wrap">
    <div class="brand">
        <div class="brand-mark">👤</div>
        <div>
            <span class="brand-name">Employee Portal</span>
            <span class="brand-sub">Hotel &amp; Restaurant Management</span>
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Welcome back</h2>
            <p>Sign in with your employee credentials</p>
        </div>

        <?php if ($error): ?>
        <div class="error-box">⚠ <?= e($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username" required placeholder="e.g. juan.delacruz"
                       value="<?= e($_POST['username'] ?? $prefill_username) ?>">
            </div>
            <div class="form-group">
                <label>Password</label>
                <input type="password" name="password" required placeholder="Enter your password"
                       value="<?= e($_POST['password'] ?? $prefill_password) ?>">
            </div>
            <button type="submit" class="btn-login">Sign In →</button>
        </form>

        <div class="cred-hint">
            <strong>First time logging in?</strong>
            Your username and temporary password were sent by HR during onboarding.<br>
            You will be asked to change your password on first login.
        </div>
    </div>

    <a href="../../index.php" class="back-link">← Back to main portal</a>
</div>

<?php if ($auto_submit && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.querySelector('form');
        if (form) form.submit();
    });
</script>
<?php endif; ?>

</body>
</html>
