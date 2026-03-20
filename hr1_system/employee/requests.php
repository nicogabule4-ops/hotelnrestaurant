<?php
require_once '_auth.php';
requireEmployee();
$db = empDB(); $eid = empId();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_request') {
    $rtid    = (int)$_POST['request_type_id'];
    $subject = $db->real_escape_string($_POST['subject'] ?? '');
    $details = $db->real_escape_string($_POST['details'] ?? '');
    $no      = generateNo('TKT', 'hr_tickets', 'ticket_no');
    $db->query("INSERT INTO hr_tickets (ticket_no,employee_id,request_type_id,subject,details) VALUES ('$no',$eid,$rtid,'$subject','$details')");
    $msg = 'success:Request submitted successfully! HR will process it shortly.';
}

$rtypes_res = $db->query("SELECT * FROM hr_request_types ORDER BY type_name");
$rtypes = []; while ($r = $rtypes_res->fetch_assoc()) $rtypes[] = $r;

$tickets_res = $db->query("SELECT t.*, rt.type_name FROM hr_tickets t JOIN hr_request_types rt ON rt.id=t.request_type_id WHERE t.employee_id=$eid ORDER BY t.created_at DESC");
$tickets = []; while ($r = $tickets_res->fetch_assoc()) $tickets[] = $r;

$status_badge = ['open'=>'badge-blue','in_progress'=>'badge-yellow','resolved'=>'badge-green','closed'=>'badge-gray'];
$priority_badge = ['low'=>'badge-gray','normal'=>'badge-blue','high'=>'badge-yellow','urgent'=>'badge-red'];

ob_start();
if ($msg) { [$t,$txt]=explode(':',$msg,2); ?>
<div class="alert alert-<?= $t==='success'?'success':'warn' ?>"><?= htmlspecialchars($txt) ?></div>
<?php } ?>

<!-- Submit Request -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-hd"><h3>📝 Submit a Request</h3></div>
    <div class="card-bd">
        <form method="POST">
            <input type="hidden" name="action" value="submit_request">
            <div class="form-row">
                <div class="form-group">
                    <label>Request Type</label>
                    <select name="request_type_id" required>
                        <option value="">Select type...</option>
                        <?php foreach ($rtypes as $rt): ?>
                        <option value="<?= $rt['id'] ?>"><?= htmlspecialchars($rt['type_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Subject</label>
                    <input type="text" name="subject" required placeholder="Brief subject of your request">
                </div>
            </div>
            <div class="form-group">
                <label>Details / Message</label>
                <textarea name="details" rows="3" placeholder="Describe your request in detail..."></textarea>
            </div>
            <button type="submit" class="btn btn-primary">Submit Request</button>
        </form>
    </div>
</div>

<!-- Request History -->
<div class="card">
    <div class="card-hd"><h3>📋 My Requests</h3></div>
    <div class="card-bd" style="padding:0;">
        <?php if (empty($tickets)): ?>
        <div class="empty"><div class="empty-ico">📋</div><h4>No requests yet</h4><p>Submit a request and track its status here.</p></div>
        <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Ticket No.</th><th>Type</th><th>Subject</th><th>Priority</th><th>Status</th><th>Submitted</th><th>Resolved On</th></tr></thead>
            <tbody>
            <?php foreach ($tickets as $t): ?>
            <tr>
                <td style="font-family:monospace;font-size:12px;"><?= htmlspecialchars($t['ticket_no']) ?></td>
                <td style="font-size:12.5px;"><?= htmlspecialchars($t['type_name']) ?></td>
                <td>
                    <div style="font-weight:600;font-size:13.5px;"><?= htmlspecialchars($t['subject']) ?></div>
                    <?php if ($t['resolution_notes']): ?>
                    <div style="font-size:12px;color:var(--sub);margin-top:2px;"><?= htmlspecialchars(substr($t['resolution_notes'],0,80)) ?></div>
                    <?php endif; ?>
                </td>
                <td><span class="badge <?= $priority_badge[$t['priority']] ?? 'badge-gray' ?>"><?= ucfirst($t['priority']) ?></span></td>
                <td><span class="badge <?= $status_badge[$t['status']] ?? 'badge-gray' ?>"><?= ucwords(str_replace('_',' ',$t['status'])) ?></span></td>
                <td style="font-size:12.5px;"><?= date('M d, Y', strtotime($t['created_at'])) ?></td>
                <td style="font-size:12.5px;"><?= $t['resolved_at'] ? date('M d, Y', strtotime($t['resolved_at'])) : '—' ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();
echo empLayout('Requests ', 'requests', $content);
?>
