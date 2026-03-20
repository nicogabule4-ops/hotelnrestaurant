<?php
require_once '_auth.php';
requireEmployee();
$db  = empDB();
$eid = empId();

// ── Current week bounds ───────────────────────────────────────────────────────
$today      = date('Y-m-d');
$week_start = date('Y-m-d', strtotime('monday this week'));
$week_end   = date('Y-m-d', strtotime('sunday this week'));

// ── Week navigation ───────────────────────────────────────────────────────────
$view_week = $_GET['week'] ?? $week_start;
$view_week = date('Y-m-d', strtotime($view_week)); // sanitize
$view_end  = date('Y-m-d', strtotime($view_week . ' +6 days'));
$prev_week = date('Y-m-d', strtotime($view_week . ' -7 days'));
$next_week = date('Y-m-d', strtotime($view_week . ' +7 days'));

// ── Load day-by-day schedule from hr3 schedules table (published entries) ────
// This is the authoritative source — written by HR3 attendance/schedules module
$day_scheds = [];
$ds_res = $db->query("
    SELECT sc.work_date, sc.is_rest_day, sc.shift_id, sc.conflict_flag,
           sc.conflict_reason, sc.is_published,
           COALESCE(s.shift_name, s.name) AS shift_name,
           s.start_time, s.end_time,
           COALESCE(s.break_minutes, s.break_duration_minutes, 60) AS break_minutes,
           COALESCE(s.regular_hours, 8) AS regular_hours
    FROM schedules sc
    LEFT JOIN shifts s ON s.id = sc.shift_id
    WHERE sc.employee_id = $eid
      AND sc.work_date BETWEEN '$view_week' AND '$view_end'
    ORDER BY sc.work_date ASC
");
if ($ds_res instanceof mysqli_result) {
    while ($r = $ds_res->fetch_assoc()) {
        $day_scheds[$r['work_date']] = $r;
    }
}

// ── Load weekly schedule records from employee_schedules (hr1 portal table) ──
// Written when HR3 publishes; used as the weekly summary view
$weekly_scheds = [];
$ws_res = $db->query("
    SELECT es.*, 
           COALESCE(s.shift_name, s.name) AS shift_name,
           s.start_time, s.end_time,
           COALESCE(s.break_minutes, s.break_duration_minutes, 60) AS break_minutes
    FROM employee_schedules es
    JOIN shifts s ON s.id = es.shift_id
    WHERE es.employee_id = $eid
    ORDER BY es.week_start DESC
    LIMIT 12
");
if ($ws_res instanceof mysqli_result) {
    while ($r = $ws_res->fetch_assoc()) $weekly_scheds[] = $r;
}

// ── Load unread schedule notifications ────────────────────────────────────────
$sched_notifs = [];
$sn_res = $db->query("
    SELECT * FROM notifications
    WHERE employee_id = $eid
      AND type IN ('schedule_published','schedule_approved','schedule_rejected','schedule_change')
    ORDER BY created_at DESC
    LIMIT 10
");
if ($sn_res instanceof mysqli_result) {
    while ($r = $sn_res->fetch_assoc()) $sched_notifs[] = $r;
}
$unread_count = count(array_filter($sched_notifs, fn($n) => !$n['is_read']));

// Mark schedule notifications as read on page load
if ($unread_count > 0) {
    $db->query("UPDATE notifications SET is_read=1
                WHERE employee_id=$eid
                  AND type IN ('schedule_published','schedule_approved','schedule_rejected','schedule_change')
                  AND is_read=0");
}

// ── Today's shift (from day-by-day schedules) ─────────────────────────────────
$today_sched = $day_scheds[$today] ?? null;

// ── Day-of-week labels ────────────────────────────────────────────────────────
$dow_labels = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
$dow_dates  = [];
for ($i = 0; $i < 7; $i++) {
    $dow_dates[] = date('Y-m-d', strtotime($view_week . " +$i days"));
}

ob_start(); ?>

<!-- ── Schedule Notification Banner ─────────────────────────────────────────── -->
<?php if ($unread_count > 0): ?>
<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:14px 18px;
            display:flex;align-items:center;gap:12px;margin-bottom:18px;">
    <span style="font-size:22px;">📅</span>
    <div>
        <div style="font-size:14px;font-weight:700;color:#1d4ed8;">
            <?= $unread_count ?> new schedule update<?= $unread_count > 1 ? 's' : '' ?>
        </div>
        <div style="font-size:12.5px;color:#3b82f6;margin-top:2px;">
            HR has published your work schedule. See details below.
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ── Today's Shift Card ─────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:18px;border-left:4px solid var(--accent);">
    <div class="card-hd"><h3>🕐 Today's Shift — <?= date('l, F j, Y') ?></h3></div>
    <div class="card-bd" style="padding:16px 22px;">
        <?php if (!$today_sched): ?>
        <div style="color:var(--sub);font-size:13.5px;">No schedule assigned for today.</div>
        <?php elseif ($today_sched['is_rest_day']): ?>
        <div style="display:flex;align-items:center;gap:10px;">
            <span style="font-size:28px;">😴</span>
            <div>
                <div style="font-size:15px;font-weight:700;color:#0f172a;">Rest Day</div>
                <div style="font-size:12.5px;color:var(--sub);">You are not scheduled to work today.</div>
            </div>
        </div>
        <?php elseif (!$today_sched['is_published']): ?>
        <div style="color:var(--sub);font-size:13.5px;">⏳ Your schedule for today has not been published yet.</div>
        <?php else: ?>
        <div style="display:flex;align-items:center;gap:20px;flex-wrap:wrap;">
            <div style="text-align:center;background:var(--accent);color:#fff;border-radius:10px;
                        padding:14px 22px;min-width:110px;">
                <div style="font-size:12px;font-weight:600;opacity:.85;letter-spacing:.05em;">SHIFT</div>
                <div style="font-size:17px;font-weight:800;margin-top:2px;">
                    <?= htmlspecialchars($today_sched['shift_name'] ?? '—') ?>
                </div>
            </div>
            <div style="display:flex;gap:24px;flex-wrap:wrap;">
                <div>
                    <div style="font-size:11px;color:var(--sub);font-weight:600;text-transform:uppercase;letter-spacing:.05em;">Time In</div>
                    <div style="font-size:20px;font-weight:800;color:#0f172a;font-family:monospace;">
                        <?= $today_sched['start_time'] ? date('h:i A', strtotime($today_sched['start_time'])) : '—' ?>
                    </div>
                </div>
                <div style="display:flex;align-items:center;color:var(--sub);font-size:20px;">→</div>
                <div>
                    <div style="font-size:11px;color:var(--sub);font-weight:600;text-transform:uppercase;letter-spacing:.05em;">Time Out</div>
                    <div style="font-size:20px;font-weight:800;color:#0f172a;font-family:monospace;">
                        <?= $today_sched['end_time'] ? date('h:i A', strtotime($today_sched['end_time'])) : '—' ?>
                    </div>
                </div>
                <div>
                    <div style="font-size:11px;color:var(--sub);font-weight:600;text-transform:uppercase;letter-spacing:.05em;">Break</div>
                    <div style="font-size:18px;font-weight:700;color:#0f172a;">
                        <?= $today_sched['break_minutes'] ?? 60 ?> min
                    </div>
                </div>
                <div>
                    <div style="font-size:11px;color:var(--sub);font-weight:600;text-transform:uppercase;letter-spacing:.05em;">Hours</div>
                    <div style="font-size:18px;font-weight:700;color:#0f172a;">
                        <?= $today_sched['regular_hours'] ?? 8 ?>h
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ── Weekly Schedule View ───────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:18px;">
    <div class="card-hd" style="flex-wrap:wrap;gap:10px;">
        <h3>📆 Weekly Schedule</h3>
        <div style="display:flex;align-items:center;gap:8px;margin-left:auto;">
            <a href="?week=<?= $prev_week ?>"
               style="display:inline-flex;align-items:center;padding:5px 12px;border:1px solid var(--border);
                      border-radius:6px;font-size:12.5px;font-weight:600;color:var(--text);
                      text-decoration:none;background:#fff;">← Prev</a>
            <span style="font-size:13px;font-weight:700;color:#0f172a;white-space:nowrap;">
                <?= date('M d', strtotime($view_week)) ?> – <?= date('M d, Y', strtotime($view_end)) ?>
                <?php if ($view_week === $week_start): ?>
                <span class="badge badge-green" style="font-size:10px;margin-left:6px;vertical-align:middle;">This Week</span>
                <?php endif; ?>
            </span>
            <a href="?week=<?= $next_week ?>"
               style="display:inline-flex;align-items:center;padding:5px 12px;border:1px solid var(--border);
                      border-radius:6px;font-size:12.5px;font-weight:600;color:var(--text);
                      text-decoration:none;background:#fff;">Next →</a>
        </div>
    </div>
    <div class="card-bd" style="padding:0;overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;min-width:620px;">
            <thead>
                <tr>
                    <?php foreach ($dow_dates as $i => $d): 
                        $is_today = ($d === $today);
                        $label    = $dow_labels[$i];
                    ?>
                    <th style="text-align:center;padding:10px 8px;font-size:11.5px;font-weight:700;
                               color:<?= $is_today ? 'var(--accent)' : 'var(--sub)' ?>;
                               border-bottom:2px solid <?= $is_today ? 'var(--accent)' : 'var(--border)' ?>;
                               text-transform:uppercase;letter-spacing:.05em;background:#f8fafc;">
                        <?= $label ?><br>
                        <span style="font-size:13px;font-weight:<?= $is_today ? '800' : '500' ?>;color:<?= $is_today ? 'var(--accent)' : '#334155' ?>;">
                            <?= date('d', strtotime($d)) ?>
                        </span>
                    </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <?php foreach ($dow_dates as $d):
                        $day   = $day_scheds[$d] ?? null;
                        $is_today = ($d === $today);
                    ?>
                    <td style="text-align:center;padding:12px 6px;vertical-align:top;
                               background:<?= $is_today ? '#f0f9ff' : 'transparent' ?>;
                               border-right:1px solid #f1f5f9;">
                        <?php if (!$day): ?>
                            <span style="color:#cbd5e1;font-size:20px;">—</span>
                            <div style="font-size:10.5px;color:#cbd5e1;margin-top:3px;">No schedule</div>
                        <?php elseif ($day['is_rest_day']): ?>
                            <span style="font-size:22px;">😴</span>
                            <div style="font-size:11px;color:#94a3b8;font-weight:600;margin-top:3px;">Rest Day</div>
                        <?php elseif (!$day['is_published']): ?>
                            <span style="font-size:18px;">⏳</span>
                            <div style="font-size:10.5px;color:#94a3b8;margin-top:3px;">Pending</div>
                        <?php elseif ($day['conflict_flag']): ?>
                            <span style="font-size:18px;">⚠️</span>
                            <div style="font-size:10.5px;color:#ef4444;font-weight:600;margin-top:3px;">Conflict</div>
                            <div style="font-size:9.5px;color:#94a3b8;margin-top:2px;max-width:80px;margin:2px auto 0;">
                                <?= htmlspecialchars(substr($day['conflict_reason'] ?? '',0,40)) ?>
                            </div>
                        <?php else: ?>
                            <div style="font-size:11.5px;font-weight:800;color:var(--accent);line-height:1.2;">
                                <?= htmlspecialchars($day['shift_name'] ?? '—') ?>
                            </div>
                            <div style="font-size:11px;color:#334155;font-weight:600;margin-top:4px;">
                                <?= $day['start_time'] ? date('h:i A', strtotime($day['start_time'])) : '' ?>
                            </div>
                            <div style="font-size:10.5px;color:var(--sub);">
                                –<?= $day['end_time'] ? date('h:i A', strtotime($day['end_time'])) : '' ?>
                            </div>
                            <div style="font-size:10px;color:#94a3b8;margin-top:3px;">
                                <?= $day['break_minutes'] ?? 60 ?>min break
                            </div>
                        <?php endif; ?>
                    </td>
                    <?php endforeach; ?>
                </tr>
            </tbody>
        </table>
    </div>
    <?php $has_any = !empty(array_filter($day_scheds, fn($d) => !$d['is_rest_day'] && $d['is_published'])); ?>
    <?php if (!$has_any && $view_week === $week_start): ?>
    <div style="text-align:center;padding:28px 20px;color:var(--sub);font-size:13.5px;">
        <div style="font-size:28px;margin-bottom:8px;">📆</div>
        <strong>No published schedule for this week yet.</strong><br>
        <span style="font-size:12.5px;">HR will publish your schedule soon. You'll be notified here.</span>
    </div>
    <?php endif; ?>
</div>

<!-- ── Upcoming Schedules (weekly summary from employee_schedules) ────────────── -->
<div class="card" style="margin-bottom:18px;">
    <div class="card-hd"><h3>📋 Schedule History</h3></div>
    <div class="card-bd" style="padding:0;">
        <?php if (empty($weekly_scheds)): ?>
        <div class="empty">
            <div class="empty-ico">📋</div>
            <h4>No schedule records</h4>
            <p>Your assigned schedules will appear here once HR publishes them.</p>
        </div>
        <?php else: ?>
        <table class="tbl">
            <thead>
                <tr>
                    <th>Week</th>
                    <th>Shift</th>
                    <th>Time</th>
                    <th>Break</th>
                    <th>Days</th>
                    <th>Status</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($weekly_scheds as $s):
                $isNow = ($s['week_start'] <= $today && $s['week_end'] >= $today);
            ?>
            <tr style="<?= $isNow ? 'background:#f0fdf4;' : '' ?>">
                <td>
                    <div style="font-weight:600;font-size:13.5px;">
                        <?= date('M d', strtotime($s['week_start'])) ?> –
                        <?= date('M d, Y', strtotime($s['week_end'])) ?>
                    </div>
                    <?php if ($isNow): ?>
                    <span class="badge badge-green" style="font-size:10px;margin-top:3px;">Current Week</span>
                    <?php endif; ?>
                </td>
                <td style="font-weight:700;color:#0f172a;">
                    <?= htmlspecialchars($s['shift_name'] ?? '—') ?>
                </td>
                <td style="font-size:13px;font-family:monospace;">
                    <?= $s['start_time'] ? date('h:i A', strtotime($s['start_time'])) : '—' ?>
                    – <?= $s['end_time'] ? date('h:i A', strtotime($s['end_time'])) : '—' ?>
                </td>
                <td style="font-size:13px;"><?= $s['break_minutes'] ?? 60 ?> min</td>
                <td style="font-size:12.5px;color:var(--sub);">
                    <?= htmlspecialchars($s['days_assigned'] ?? '—') ?>
                </td>
                <td>
                    <?php if (!empty($s['is_published'])): ?>
                    <span class="badge badge-green" style="font-size:10.5px;">✓ Published</span>
                    <?php else: ?>
                    <span class="badge badge-yellow" style="font-size:10.5px;">Pending</span>
                    <?php endif; ?>
                </td>
                <td style="font-size:12.5px;color:var(--sub);">
                    <?= htmlspecialchars($s['notes'] ?? '—') ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ── Schedule Notifications ─────────────────────────────────────────────────── -->
<?php if (!empty($sched_notifs)): ?>
<div class="card">
    <div class="card-hd">
        <h3>🔔 Schedule Notifications</h3>
        <span class="badge badge-blue"><?= count($sched_notifs) ?></span>
    </div>
    <div class="card-bd" style="padding:0;">
        <?php foreach ($sched_notifs as $n): ?>
        <div style="padding:14px 20px;border-bottom:1px solid #f1f5f9;display:flex;gap:14px;align-items:flex-start;
                    background:<?= $n['is_read'] ? '#fff' : '#f0f9ff' ?>;">
            <div style="font-size:20px;flex-shrink:0;">
                <?= $n['type'] === 'schedule_published' ? '📅' : ($n['type'] === 'schedule_approved' ? '✅' : '❌') ?>
            </div>
            <div style="flex:1;">
                <div style="font-size:13.5px;font-weight:<?= $n['is_read'] ? '500' : '700' ?>;color:#0f172a;">
                    <?= htmlspecialchars($n['title']) ?>
                </div>
                <div style="font-size:12.5px;color:var(--sub);margin-top:3px;line-height:1.5;">
                    <?= htmlspecialchars($n['message'] ?? '') ?>
                </div>
                <div style="font-size:11px;color:#94a3b8;margin-top:5px;">
                    <?= date('M d, Y g:i A', strtotime($n['created_at'])) ?>
                </div>
            </div>
            <?php if (!$n['is_read']): ?>
            <span class="badge badge-blue" style="font-size:9.5px;flex-shrink:0;">New</span>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php
$content = ob_get_clean();
echo empLayout('Work Schedule', 'schedule', $content);
?>