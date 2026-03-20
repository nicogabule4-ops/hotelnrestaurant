<?php
require_once '_auth.php';
requireEmployee();
$db = empDB(); $eid = empId();

// Get employee's department
$emp_dept = $db->query("SELECT department_id FROM employees WHERE id=$eid")->fetch_assoc()['department_id'] ?? 0;

$ann_res = $db->query("SELECT * FROM announcements WHERE (target_audience='all' OR (target_audience='department' AND department_id=$emp_dept)) AND (expires_at IS NULL OR expires_at >= CURDATE()) ORDER BY is_pinned DESC, created_at DESC");
$anns = []; while ($a = $ann_res->fetch_assoc()) $anns[] = $a;

// Leave request status updates
$lv_res = $db->query("SELECT lr.*, lt.type_name FROM leave_requests lr JOIN leave_types lt ON lt.id=lr.leave_type_id WHERE lr.employee_id=$eid AND lr.status != 'pending' ORDER BY lr.reviewed_at DESC LIMIT 10");
$lvs = []; while ($r = $lv_res->fetch_assoc()) $lvs[] = $r;

// Ticket updates
$tkt_res = $db->query("SELECT t.*, rt.type_name FROM hr_tickets t JOIN hr_request_types rt ON rt.id=t.request_type_id WHERE t.employee_id=$eid AND t.status IN ('resolved','closed') ORDER BY t.resolved_at DESC LIMIT 10");
$tkts = []; while ($r = $tkt_res->fetch_assoc()) $tkts[] = $r;

$cat_colors = ['general'=>'badge-gray','hr_update'=>'badge-blue','policy'=>'badge-yellow','event'=>'badge-green','urgent'=>'badge-red'];

ob_start(); ?>

<!-- Announcements -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-hd">
        <h3>📢 Announcements</h3>
        <span class="badge badge-blue"><?= count($anns) ?> active</span>
    </div>
    <div class="card-bd" style="padding:0;">
        <?php if (empty($anns)): ?>
        <div class="empty"><div class="empty-ico">📢</div><h4>No announcements</h4><p>Check back later for HR updates.</p></div>
        <?php else: foreach ($anns as $a): ?>
        <div style="padding:16px 22px;border-bottom:1px solid #f1f5f9;display:flex;gap:14px;align-items:flex-start;">
            <div style="font-size:22px;flex-shrink:0;"><?= $a['is_pinned'] ? '📌' : '📣' ?></div>
            <div style="flex:1;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                    <div style="font-size:15px;font-weight:700;color:#0f172a;"><?= htmlspecialchars($a['title']) ?></div>
                    <span class="badge <?= $cat_colors[$a['category']] ?? 'badge-gray' ?>"><?= ucwords(str_replace('_',' ',$a['category'])) ?></span>
                    <?php if ($a['is_pinned']): ?><span class="badge badge-yellow">Pinned</span><?php endif; ?>
                </div>
                <div style="font-size:13.5px;color:#334155;line-height:1.65;"><?= nl2br(htmlspecialchars($a['content'])) ?></div>
                <div style="font-size:11.5px;color:#94a3b8;margin-top:8px;">
                    Posted <?= date('M d, Y g:i A', strtotime($a['created_at'])) ?>
                    <?php if ($a['expires_at']): ?> &bull; Expires <?= date('M d, Y', strtotime($a['expires_at'])) ?><?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>
</div>

<!-- Leave Updates -->
<?php if (!empty($lvs)): ?>
<div class="card" style="margin-bottom:20px;">
    <div class="card-hd"><h3>📅 Leave Request Updates</h3></div>
    <div class="card-bd" style="padding:0;">
        <table class="tbl">
            <thead><tr><th>Leave Type</th><th>Dates</th><th>Days</th><th>Status</th><th>HR Remarks</th><th>Reviewed</th></tr></thead>
            <tbody>
            <?php foreach ($lvs as $l): ?>
            <tr>
                <td style="font-weight:600;"><?= htmlspecialchars($l['type_name']) ?></td>
                <td style="font-size:12.5px;"><?= date('M d', strtotime($l['start_date'])) ?> – <?= date('M d, Y', strtotime($l['end_date'])) ?></td>
                <td><?= $l['total_days'] ?></td>
                <td><span class="badge <?= $l['status']==='approved'?'badge-green':'badge-red' ?>"><?= ucfirst($l['status']) ?></span></td>
                <td style="font-size:12.5px;color:var(--sub);"><?= htmlspecialchars($l['hr_remarks'] ?? '—') ?></td>
                <td style="font-size:12.5px;"><?= $l['reviewed_at'] ? date('M d, Y', strtotime($l['reviewed_at'])) : '—' ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Ticket Updates -->
<?php if (!empty($tkts)): ?>
<div class="card">
    <div class="card-hd"><h3>✅ Resolved Requests</h3></div>
    <div class="card-bd" style="padding:0;">
        <table class="tbl">
            <thead><tr><th>Ticket</th><th>Type</th><th>Subject</th><th>Status</th><th>Resolution</th><th>Resolved</th></tr></thead>
            <tbody>
            <?php foreach ($tkts as $t): ?>
            <tr>
                <td style="font-family:monospace;font-size:12px;"><?= htmlspecialchars($t['ticket_no']) ?></td>
                <td style="font-size:12.5px;"><?= htmlspecialchars($t['type_name']) ?></td>
                <td style="font-size:13.5px;font-weight:600;"><?= htmlspecialchars($t['subject']) ?></td>
                <td><span class="badge <?= $t['status']==='resolved'?'badge-green':'badge-gray' ?>"><?= ucfirst($t['status']) ?></span></td>
                <td style="font-size:12.5px;color:var(--sub);"><?= htmlspecialchars(substr($t['resolution_notes'] ?? '—', 0, 80)) ?></td>
                <td style="font-size:12.5px;"><?= $t['resolved_at'] ? date('M d, Y', strtotime($t['resolved_at'])) : '—' ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php
$content = ob_get_clean();
echo empLayout('Notifications', 'notifications', $content);
?>
