<?php
require_once '_auth.php';
requireEmployee();
$db = empDB(); $eid = empId();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply_leave') {
    $lt   = (int)$_POST['leave_type_id'];
    $sd   = $db->real_escape_string($_POST['start_date']);
    $ed   = $db->real_escape_string($_POST['end_date']);
    $days = max(1, (int)((strtotime($ed) - strtotime($sd)) / 86400) + 1);
    $rsn  = $db->real_escape_string($_POST['reason'] ?? '');
    $no   = generateNo('LV', 'leave_requests', 'request_no');
    $db->query("INSERT INTO leave_requests (request_no,employee_id,leave_type_id,start_date,end_date,total_days,reason) VALUES ('$no',$eid,$lt,'$sd','$ed',$days,'$rsn')");
    $msg  = 'success:Leave request submitted! HR will review it shortly.';
}

// Leave balances
$balances_res = $db->query("SELECT lb.*, lt.type_name, lt.is_paid FROM leave_balances lb JOIN leave_types lt ON lt.id=lb.leave_type_id WHERE lb.employee_id=$eid AND lb.year=YEAR(CURDATE()) ORDER BY lt.type_name");
$balances = []; while ($r = $balances_res->fetch_assoc()) $balances[] = $r;

// Leave types for dropdown
$ltypes_res = $db->query("SELECT * FROM leave_types ORDER BY type_name");
$ltypes = []; while ($r = $ltypes_res->fetch_assoc()) $ltypes[] = $r;

// Leave history
$hist_res = $db->query("SELECT lr.*, lt.type_name FROM leave_requests lr JOIN leave_types lt ON lt.id=lr.leave_type_id WHERE lr.employee_id=$eid ORDER BY lr.created_at DESC LIMIT 30");
$history = []; while ($r = $hist_res->fetch_assoc()) $history[] = $r;

$status_badge = ['pending'=>'badge-yellow','approved'=>'badge-green','rejected'=>'badge-red'];

ob_start();
if ($msg) { [$t,$txt]=explode(':',$msg,2); ?>
<div class="alert alert-<?= $t==='success'?'success':'warn' ?>"><?= htmlspecialchars($txt) ?></div>
<?php } ?>

<!-- Leave Balances -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-hd"><h3>📊 Leave Balances — <?= date('Y') ?></h3></div>
    <div class="card-bd" style="padding:0;">
        <?php if (empty($balances)): ?>
        <div class="empty"><div class="empty-ico">📊</div><p>No leave balances set yet. Contact HR.</p></div>
        <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Leave Type</th><th>Total Days</th><th>Used</th><th>Remaining</th><th>Type</th></tr></thead>
            <tbody>
            <?php foreach ($balances as $b): ?>
            <tr>
                <td style="font-weight:600;"><?= htmlspecialchars($b['type_name']) ?></td>
                <td><?= $b['total_days'] ?></td>
                <td><?= number_format($b['used_days'],1) ?></td>
                <td>
                    <strong style="color:<?= $b['remaining_days']>3?'#15803d':($b['remaining_days']>0?'#a16207':'#dc2626') ?>">
                        <?= number_format($b['remaining_days'],1) ?>
                    </strong>
                </td>
                <td><span class="badge <?= $b['is_paid']?'badge-green':'badge-gray' ?>"><?= $b['is_paid']?'Paid':'Unpaid' ?></span></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- Apply for Leave -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-hd"><h3>📝 Apply for Leave</h3></div>
    <div class="card-bd">
        <form method="POST">
            <input type="hidden" name="action" value="apply_leave">
            <div class="form-row">
                <div class="form-group">
                    <label>Leave Type</label>
                    <select name="leave_type_id" required>
                        <option value="">Select type...</option>
                        <?php foreach ($ltypes as $lt): ?>
                        <option value="<?= $lt['id'] ?>"><?= htmlspecialchars($lt['type_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Reason</label>
                    <input type="text" name="reason" placeholder="Brief reason for leave" required>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Start Date</label>
                    <input type="date" name="start_date" required min="<?= date('Y-m-d') ?>">
                </div>
                <div class="form-group">
                    <label>End Date</label>
                    <input type="date" name="end_date" required min="<?= date('Y-m-d') ?>">
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Submit Leave Request</button>
        </form>
    </div>
</div>

<!-- Leave History -->
<div class="card">
    <div class="card-hd"><h3>📋 Leave History</h3></div>
    <div class="card-bd" style="padding:0;">
        <?php if (empty($history)): ?>
        <div class="empty"><div class="empty-ico">📋</div><p>No leave requests yet.</p></div>
        <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Request No.</th><th>Leave Type</th><th>Start</th><th>End</th><th>Days</th><th>Status</th><th>Remarks</th></tr></thead>
            <tbody>
            <?php foreach ($history as $h): ?>
            <tr>
                <td style="font-family:monospace;font-size:12.5px;"><?= htmlspecialchars($h['request_no']) ?></td>
                <td><?= htmlspecialchars($h['type_name']) ?></td>
                <td><?= date('M d, Y', strtotime($h['start_date'])) ?></td>
                <td><?= date('M d, Y', strtotime($h['end_date'])) ?></td>
                <td><?= $h['total_days'] ?> day<?= $h['total_days']!=1?'s':'' ?></td>
                <td><span class="badge <?= $status_badge[$h['status']] ?? 'badge-gray' ?>"><?= ucfirst($h['status']) ?></span></td>
                <td style="font-size:12.5px;color:var(--sub);"><?= htmlspecialchars($h['hr_remarks'] ?? '—') ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();
echo empLayout('Leave Management', 'leave', $content);
?>
