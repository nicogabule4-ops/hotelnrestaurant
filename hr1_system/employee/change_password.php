<?php
require_once '../includes/db.php';
if (!isset($_SESSION['emp_id'])) { header('Location: login.php'); exit; }

$db  = getDB();
$eid = (int)$_SESSION['emp_id'];
$error = $success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $np  = $_POST['new_password'] ?? '';
    $cp  = $_POST['confirm_password'] ?? '';

    if (strlen($np) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($np !== $cp) {
        $error = 'Passwords do not match.';
    } else {
        $hashed = password_hash($np, PASSWORD_DEFAULT);
        $acc_id = (int)$_SESSION['emp_acc_id'];
        $db->query("UPDATE employee_accounts SET password='$hashed', must_change_password=0 WHERE id=$acc_id");
        $_SESSION['emp_must_change'] = 0;
        header('Location: dashboard.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Change Password — Employee Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=Outfit:wght@400;500;600&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{--bg:#0a0f1e;--card:#111827;--border:rgba(255,255,255,.08);--accent:#3b82f6;--text:#f1f5f9;--sub:#94a3b8;--input-bg:#1e293b;}
body{font-family:'Outfit',sans-serif;background:var(--bg);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;
    background-image:radial-gradient(ellipse 70% 60% at 10% 0%,rgba(59,130,246,.15) 0%,transparent 55%);}
.wrap{width:100%;max-width:440px;animation:fadeUp .5s ease both;}
@keyframes fadeUp{from{opacity:0;transform:translateY(18px)}to{opacity:1;transform:translateY(0)}}
.icon{width:56px;height:56px;border-radius:16px;background:linear-gradient(135deg,#f59e0b,#ef4444);display:flex;align-items:center;justify-content:center;font-size:24px;margin:0 auto 20px;}
.card{background:var(--card);border:1px solid var(--border);border-radius:20px;padding:40px 36px;box-shadow:0 24px 80px rgba(0,0,0,.5);}
.card h2{font-family:'Syne',sans-serif;font-size:24px;font-weight:800;color:var(--text);margin-bottom:6px;text-align:center;}
.card p{font-size:13.5px;color:var(--sub);text-align:center;margin-bottom:26px;line-height:1.6;}
.alert-warn{background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.3);border-radius:10px;padding:11px 14px;margin-bottom:16px;font-size:13px;color:#fca5a5;}
.form-group{margin-bottom:16px;}
.form-group label{display:block;font-size:11.5px;font-weight:600;letter-spacing:.07em;text-transform:uppercase;color:var(--sub);margin-bottom:6px;}
.form-group input{width:100%;padding:12px 15px;background:var(--input-bg);border:1.5px solid var(--border);border-radius:10px;font-family:'Outfit',sans-serif;font-size:14.5px;color:var(--text);outline:none;transition:border-color .2s,box-shadow .2s;}
.form-group input:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(59,130,246,.15);}
.btn{width:100%;padding:13px;background:linear-gradient(135deg,#3b82f6,#2563eb);color:#fff;border:none;border-radius:10px;cursor:pointer;font-family:'Outfit',sans-serif;font-size:15px;font-weight:600;transition:opacity .2s;}
.btn:hover{opacity:.9;}
.rules{margin-top:14px;padding:12px 14px;background:rgba(59,130,246,.08);border:1px solid rgba(59,130,246,.15);border-radius:10px;font-size:12px;color:#93c5fd;line-height:1.8;}
</style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <div class="icon">🔑</div>
        <h2>Set Your Password</h2>
        <p>This is your first login. Please set a new secure password to continue.</p>

        <?php if ($error): ?>
        <div class="alert-warn">⚠ <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>New Password</label>
                <input type="password" name="new_password" required placeholder="At least 8 characters">
            </div>
            <div class="form-group">
                <label>Confirm Password</label>
                <input type="password" name="confirm_password" required placeholder="Re-enter password">
            </div>
            <button type="submit" class="btn">Set Password & Continue →</button>
        </form>

        <div class="rules">
            🔐 Password requirements: at least 8 characters. We recommend mixing letters, numbers, and symbols.
        </div>
    </div>
</div>
</body>
</html>
