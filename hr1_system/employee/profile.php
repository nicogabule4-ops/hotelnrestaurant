<?php
require_once '_auth.php';
requireEmployee();
$db = empDB(); $eid = empId();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'update_profile') {
        $phone   = $db->real_escape_string($_POST['phone'] ?? '');
        $address = $db->real_escape_string($_POST['address'] ?? '');
        $db->query("UPDATE employees SET phone='$phone', address='$address' WHERE id=$eid");
        $msg = 'success:Profile updated successfully.';
    }
}

$emp = $db->query("SELECT e.*, d.dept_name FROM employees e LEFT JOIN departments d ON d.id=e.department_id WHERE e.id=$eid")->fetch_assoc();
$acc = $db->query("SELECT qr_token FROM employee_accounts WHERE employee_id=$eid LIMIT 1")->fetch_assoc();
$qr_token = $acc['qr_token'] ?? null;

ob_start();
if ($msg) { [$t,$txt]=explode(':',$msg,2); ?>
<div class="alert alert-<?= $t==='success'?'success':'warn' ?>"><?= htmlspecialchars($txt) ?></div>
<?php } ?>

<div style="display:grid;grid-template-columns:280px 1fr;gap:20px;">

    <!-- Profile Card -->
    <div>
        <div class="card">
            <div class="card-bd" style="text-align:center;padding:28px 20px;">
                <div style="width:72px;height:72px;border-radius:50%;background:linear-gradient(135deg,#3b82f6,#06d6a0);display:flex;align-items:center;justify-content:center;font-size:28px;font-weight:700;color:#fff;margin:0 auto 14px;font-family:'Syne',sans-serif;">
                    <?= strtoupper(substr($emp['first_name'],0,1)) ?>
                </div>
                <div style="font-family:'Syne',sans-serif;font-size:18px;font-weight:800;color:#0f172a;"><?= htmlspecialchars($emp['first_name'].' '.$emp['last_name']) ?></div>
                <div style="font-size:13px;color:var(--sub);margin-top:4px;"><?= htmlspecialchars($emp['position'] ?? '—') ?></div>
                <div style="margin-top:10px;"><span class="badge badge-blue"><?= htmlspecialchars($emp['employee_no']) ?></span></div>
            </div>
            <div class="card-bd" style="border-top:1px solid var(--border);padding-top:16px;">
                <div style="display:flex;flex-direction:column;gap:10px;font-size:13px;">
                    <div><span style="color:var(--sub);">Department</span><div style="font-weight:600;color:#0f172a;margin-top:2px;"><?= htmlspecialchars($emp['dept_name'] ?? '—') ?></div></div>
                    <div><span style="color:var(--sub);">Employment</span><div style="font-weight:600;color:#0f172a;margin-top:2px;"><?= ucfirst(str_replace('_',' ',$emp['employment_type'] ?? '')) ?></div></div>
                    <div><span style="color:var(--sub);">Date Hired</span><div style="font-weight:600;color:#0f172a;margin-top:2px;"><?= $emp['date_hired'] ? date('M d, Y', strtotime($emp['date_hired'])) : '—' ?></div></div>
                    <div><span style="color:var(--sub);">Status</span><div style="margin-top:4px;"><span class="badge badge-green"><?= ucfirst($emp['status'] ?? '') ?></span></div></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Editable Details -->
    <div>
        <div class="card">
            <div class="card-hd"><h3>Personal Information</h3></div>
            <div class="card-bd">
                <form method="POST">
                    <input type="hidden" name="action" value="update_profile">
                    <div class="form-row">
                        <div class="form-group">
                            <label>First Name</label>
                            <input type="text" value="<?= htmlspecialchars($emp['first_name']) ?>" disabled style="opacity:.6;">
                        </div>
                        <div class="form-group">
                            <label>Last Name</label>
                            <input type="text" value="<?= htmlspecialchars($emp['last_name']) ?>" disabled style="opacity:.6;">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Email</label>
                            <input type="email" value="<?= htmlspecialchars($emp['email'] ?? '') ?>" disabled style="opacity:.6;">
                        </div>
                        <div class="form-group">
                            <label>Phone (editable)</label>
                            <input type="tel" name="phone" value="<?= htmlspecialchars($emp['phone'] ?? '') ?>" placeholder="09XXXXXXXXX">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Address (editable)</label>
                        <input type="text" name="address" value="<?= htmlspecialchars($emp['address'] ?? '') ?>" placeholder="Your current address">
                    </div>
                    <div class="alert alert-info" style="font-size:12.5px;">Name, email, position, and department can only be changed by HR.</div>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- QR Code Card -->
<div style="margin-top:20px;">
    <div class="card">
        <div class="card-hd" style="display:flex;align-items:center;gap:10px;">
            <span style="font-size:20px;">🔲</span>
            <h3 style="margin:0;">My Employee QR Code</h3>
        </div>
        <div class="card-bd">
            <?php if ($qr_token): ?>
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:32px;">
                <!-- QR Code rendered via qrserver API -->
                <div style="text-align:center;">
                    <img
                        src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=<?= urlencode($qr_token) ?>&bgcolor=ffffff&color=0f172a&qzone=2"
                        alt="Employee QR Code"
                        style="width:200px;height:200px;border-radius:12px;border:2px solid var(--border);display:block;"
                    >
                    <div style="margin-top:10px;font-size:11px;color:var(--sub);letter-spacing:.05em;font-family:monospace;"><?= htmlspecialchars($qr_token) ?></div>
                </div>
                <!-- Info panel -->
                <div style="flex:1;min-width:200px;">
                    <div style="font-size:15px;font-weight:700;color:#0f172a;margin-bottom:6px;">Your Unique Identity QR</div>
                    <p style="font-size:13px;color:var(--sub);line-height:1.7;margin-bottom:14px;">
                        This QR code is uniquely assigned to you by the system when your account was created.
                        It can be used for attendance scanning, identity verification, and access control.
                    </p>
                    <div style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                        <div><span style="color:var(--sub);">Employee No.</span> <strong style="color:#0f172a;"><?= htmlspecialchars($emp['employee_no']) ?></strong></div>
                        <div><span style="color:var(--sub);">Name</span> <strong style="color:#0f172a;"><?= htmlspecialchars($emp['first_name'].' '.$emp['last_name']) ?></strong></div>
                    </div>
                    <div style="margin-top:16px;">
                        <a
                            href="https://api.qrserver.com/v1/create-qr-code/?size=400x400&data=<?= urlencode($qr_token) ?>&bgcolor=ffffff&color=0f172a&qzone=2"
                            download="qr_<?= htmlspecialchars($emp['employee_no']) ?>.png"
                            target="_blank"
                            class="btn btn-primary"
                            style="font-size:13px;padding:8px 18px;text-decoration:none;display:inline-block;"
                        >⬇ Download QR Code</a>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <div class="alert alert-info" style="font-size:13px;">
                <strong>No QR code assigned yet.</strong><br>
                Your QR code will be automatically generated once HR completes the <em>Account Creation</em> step in your onboarding checklist.
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
echo empLayout('My Profile', 'profile', $content);
?>
