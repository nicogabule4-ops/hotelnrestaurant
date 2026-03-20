<?php
require_once '_auth.php';
requireEmployee();
$db = empDB(); $eid = empId();

$month = (int)($_GET['month'] ?? date('n'));
$year  = (int)($_GET['year']  ?? date('Y'));
if ($month < 1 || $month > 12) $month = (int)date('n');
if ($year < 2020 || $year > 2030) $year = (int)date('Y');

$logs_res = $db->query("SELECT * FROM attendance_logs WHERE employee_id=$eid AND MONTH(log_date)=$month AND YEAR(log_date)=$year ORDER BY log_date DESC, time_in ASC");
$logs = []; while ($r = $logs_res->fetch_assoc()) $logs[] = $r;

$present_days = $absent_days = $late_days = $half_days = [];
foreach ($logs as $l) {
    $day = $l['log_date'];
    if ($l['status']==='present' && !in_array($day, $present_days)) $present_days[] = $day;
    elseif ($l['status']==='absent' && !in_array($day, $absent_days)) $absent_days[] = $day;
    elseif ($l['status']==='late' && !in_array($day, $late_days)) $late_days[] = $day;
    elseif ($l['status']==='half_day' && !in_array($day, $half_days)) $half_days[] = $day;
}
$present = count($present_days);
$absent = count($absent_days);
$late = count($late_days);
$half = count($half_days);

$status_badge = ['present'=>'badge-green','absent'=>'badge-red','late'=>'badge-yellow','half_day'=>'badge-yellow','on_leave'=>'badge-blue'];
$monthName = date('F Y', mktime(0,0,0,$month,1,$year));

ob_start();
?>
<div style="display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap;">
    <form method="GET" style="display:flex;gap:8px;align-items:center;">
        <select name="month" class="btn btn-outline btn-sm" style="padding:7px 12px;font-size:13px;">
            <?php for($m=1;$m<=12;$m++): ?>
            <option value="<?=$m?>" <?=$m===$month?'selected':''?>><?=date('F',mktime(0,0,0,$m,1))?></option>
            <?php endfor; ?>
        </select>
        <select name="year" class="btn btn-outline btn-sm" style="padding:7px 12px;font-size:13px;">
            <?php for($y=date('Y');$y>=2023;$y--): ?>
            <option value="<?=$y?>" <?=$y===$year?'selected':''?>><?=$y?></option>
            <?php endfor; ?>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">View</button>
    </form>
    <span style="font-size:14px;font-weight:600;color:var(--sub);"><?= $monthName ?></span>
</div>

<div class="stat-grid" style="margin-bottom:20px;">
    <div class="stat-card"><div class="stat-ico">✅</div><div class="stat-val"><?=$present?></div><div class="stat-lbl">Days Present</div></div>
    <div class="stat-card"><div class="stat-ico">❌</div><div class="stat-val"><?=$absent?></div><div class="stat-lbl">Absences</div></div>
    <div class="stat-card"><div class="stat-ico">⏰</div><div class="stat-val"><?=$late?></div><div class="stat-lbl">Late</div></div>
    <div class="stat-card"><div class="stat-ico">🌗</div><div class="stat-val"><?=$half?></div><div class="stat-lbl">Half Day</div></div>
</div>

<div class="card">
    <div class="card-hd"><h3>🕐 Daily Time Record — <?= $monthName ?></h3></div>
    <div class="card-bd" style="padding:0;">
        <?php if (empty($logs)): ?>
        <div class="empty"><div class="empty-ico">🕐</div><h4>No records</h4><p>No attendance records found for <?= $monthName ?>.</p></div>
        <?php else: ?>
        <table class="tbl">
            <thead><tr>
                <th>Date</th><th>Day</th><th>Time In</th><th>Time Out</th>
                <th>Total Hours</th><th>Overtime</th><th>Status</th><th>Remarks</th>
            </tr></thead>
            <tbody>
            <?php foreach ($logs as $l): ?>
            <tr>
                <td><?= date('M d, Y', strtotime($l['log_date'])) ?></td>
                <td><?= date('D', strtotime($l['log_date'])) ?></td>
                <td><?= $l['time_in'] ? date('g:i A', strtotime($l['time_in'])) : '—' ?></td>
                <td><?= $l['time_out'] ? date('g:i A', strtotime($l['time_out'])) : '—' ?></td>
                <td><?= $l['total_hours'] ? number_format($l['total_hours'], 2) . ' hrs' : '—' ?></td>
                <td><?= $l['ot_hours'] > 0 ? number_format($l['ot_hours'], 2) . ' hrs' : '—' ?></td>
                <td><span class="badge <?= $status_badge[$l['status']] ?? 'badge-gray' ?>"><?= ucfirst(str_replace('_',' ',$l['status'])) ?></span></td>
                <td style="color:var(--sub);font-size:12.5px;"><?= htmlspecialchars($l['remarks'] ?? '—') ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();
echo empLayout('Attendance & DTR', 'attendance', $content);
?>
