<?php
require_once '_auth.php';
requireEmployee();

$db  = empDB();
$eid = empId();

// Stats
$att  = $db->query("SELECT COUNT(*) c FROM attendance_logs WHERE employee_id=$eid AND MONTH(log_date)=MONTH(CURDATE()) AND YEAR(log_date)=YEAR(CURDATE()) AND status='present'")->fetch_assoc()['c'] ?? 0;
$abs  = $db->query("SELECT COUNT(*) c FROM attendance_logs WHERE employee_id=$eid AND MONTH(log_date)=MONTH(CURDATE()) AND status='absent'")->fetch_assoc()['c'] ?? 0;
$late = $db->query("SELECT COUNT(*) c FROM attendance_logs WHERE employee_id=$eid AND MONTH(log_date)=MONTH(CURDATE()) AND status='late'")->fetch_assoc()['c'] ?? 0;

// Leave balance totals
$lv_res = $db->query("SELECT SUM(remaining_days) s FROM leave_balances WHERE employee_id=$eid AND year=YEAR(CURDATE())");
$lv_bal = $lv_res ? ($lv_res->fetch_assoc()['s'] ?? 0) : 0;

// Pending leave requests
$lv_pend = $db->query("SELECT COUNT(*) c FROM leave_requests WHERE employee_id=$eid AND status='pending'")->fetch_assoc()['c'] ?? 0;

// Latest payslip
$ps = $db->query("SELECT ps.*, pp.period_label, pp.pay_date FROM payslips ps JOIN payroll_periods pp ON pp.id=ps.period_id WHERE ps.employee_id=$eid ORDER BY pp.pay_date DESC LIMIT 1")->fetch_assoc();

// Announcements
$ann_res = $db->query("SELECT * FROM announcements WHERE (target_audience='all' OR department_id=(SELECT department_id FROM employees WHERE id=$eid)) AND (expires_at IS NULL OR expires_at >= CURDATE()) ORDER BY is_pinned DESC, created_at DESC LIMIT 5");
$anns = [];
while ($a = $ann_res->fetch_assoc()) $anns[] = $a;

// Upcoming schedule
$sched = $db->query("SELECT es.*, s.shift_name, s.start_time, s.end_time FROM employee_schedules es JOIN shifts s ON s.id=es.shift_id WHERE es.employee_id=$eid AND es.week_end >= CURDATE() ORDER BY es.week_start ASC LIMIT 1")->fetch_assoc();

// Pending requests
$req_pend = $db->query("SELECT COUNT(*) c FROM hr_tickets WHERE employee_id=$eid AND status IN ('open','in_progress')")->fetch_assoc()['c'] ?? 0;

// ── Learning Materials ───────────────────────────────────────────────────────
// Fetches ALL published materials visible to this employee:
//   - target_type = 'all'  → every active employee sees it
//   - target_type = 'department' → matches employee's department_id
//   - target_type = 'position'   → matches employee's job_position_id
// Progress and assignment rows are LEFT-JOINed so the material always shows
// even if autoAssign hadn't inserted a row yet (graceful fallback).
$learning_items      = [];
$learning_total      = 0;
$learning_completed  = 0;
$learning_unread     = 0;

$tbl_check = $db->query("SHOW TABLES LIKE 'learning_materials'");
if ($tbl_check && $tbl_check->num_rows > 0) {

    // Get employee's dept & position for audience matching
    $emp_row = $db->query("SELECT department_id, job_position_id FROM employees WHERE id=$eid")->fetch_assoc();
    $emp_dept = (int)($emp_row['department_id']   ?? 0);
    $emp_pos  = (int)($emp_row['job_position_id'] ?? 0);

    // Fetch ALL published materials the employee should see, with their progress
    $sql = "
        SELECT
            lm.id,
            lm.title,
            lm.description,
            lm.content_type,
            lm.file_path,
            lm.file_name,
            lm.is_mandatory,
            lm.publish_date,
            lm.target_type,
            lc.name  AS cat_name,
            COALESCE(lp.status,       'not_started') AS prog_status,
            COALESCE(lp.progress_pct, 0)             AS progress_pct,
            lp.completed_at,
            la.due_date,
            la.assigned_date
        FROM learning_materials lm
        LEFT JOIN learning_categories lc
               ON lc.id = lm.category_id
        LEFT JOIN learning_assignments la
               ON la.material_id  = lm.id
              AND la.employee_id  = $eid
        LEFT JOIN learning_progress lp
               ON lp.material_id  = lm.id
              AND lp.employee_id  = $eid
        WHERE lm.is_published = 1
          AND (
                lm.target_type = 'all'
             OR (lm.target_type = 'department' AND lm.target_id = $emp_dept)
             OR (lm.target_type = 'position'   AND lm.target_id = $emp_pos)
             OR la.employee_id  = $eid
          )
        ORDER BY lm.is_mandatory DESC, lm.publish_date DESC
    ";

    $lq = $db->query($sql);
    if ($lq) {
        while ($row = $lq->fetch_assoc()) {
            $learning_total++;
            if ($row['prog_status'] === 'completed') $learning_completed++;
            $learning_items[] = $row;
        }
    }

    // Unread learning notifications
    $ln = $db->query("SELECT COUNT(*) c FROM learning_notifications WHERE employee_id=$eid AND is_read=0");
    $learning_unread = $ln ? (int)$ln->fetch_assoc()['c'] : 0;
}

// Helpers
$ct_icons  = ['video'=>'🎬','pdf'=>'📄','document'=>'📝','course'=>'🎓','manual'=>'📚','other'=>'📎'];
$ps_bg     = ['not_started'=>'#f1f5f9','in_progress'=>'#dbeafe','completed'=>'#dcfce7'];
$ps_text   = ['not_started'=>'#64748b','in_progress'=>'#1d4ed8','completed'=>'#15803d'];
$ps_labels = ['not_started'=>'Not Started','in_progress'=>'In Progress','completed'=>'Completed'];

// Build the hr2 public base URL dynamically.
// dashboard.php is at  …/hr1_system/employee/dashboard.php
// Files are stored at  …/hr2/uploads/learning/filename.ext
// Strip /hr1_system/... from SCRIPT_NAME to get the project root, then append /hr2
$_proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$_host    = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_root    = preg_replace('#/hr1_system/.*$#', '', $_SERVER['SCRIPT_NAME'] ?? '');
$hr2_base = $_proto . '://' . $_host . $_root . '/hr2';
// Usage: $hr2_base . '/' . $item['file_path']
// e.g.  http://localhost/HRSystem/hr2/uploads/learning/1234_file.pdf

ob_start();
?>
<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-ico">🕐</div>
        <div class="stat-val"><?= $att ?></div>
        <div class="stat-lbl">Days Present (This Month)</div>
    </div>
    <div class="stat-card">
        <div class="stat-ico">📅</div>
        <div class="stat-val"><?= number_format($lv_bal, 1) ?></div>
        <div class="stat-lbl">Leave Days Remaining</div>
    </div>
    <div class="stat-card">
        <div class="stat-ico">⚠️</div>
        <div class="stat-val"><?= $late ?></div>
        <div class="stat-lbl">Late This Month</div>
    </div>
    <div class="stat-card">
        <div class="stat-ico">📋</div>
        <div class="stat-val"><?= $req_pend ?></div>
        <div class="stat-lbl">Pending Requests</div>
    </div>
    <a href="#my-learning" style="text-decoration:none;color:inherit;display:block;"
       onclick="document.getElementById('my-learning').scrollIntoView({behavior:'smooth'});return false;">
    <div class="stat-card" style="position:relative;cursor:pointer;transition:box-shadow .2s,transform .15s;"
         onmouseenter="this.style.boxShadow='0 4px 20px rgba(59,130,246,.18)';this.style.transform='translateY(-2px)'"
         onmouseleave="this.style.boxShadow='';this.style.transform=''">
        <div class="stat-ico">📚</div>
        <div class="stat-val"><?= $learning_completed ?>/<?= $learning_total ?></div>
        <div class="stat-lbl">Training Completed</div>
        <div style="font-size:10.5px;color:#3b82f6;font-weight:600;margin-top:5px;">View materials ↓</div>
        <?php if ($learning_unread > 0): ?>
        <span style="position:absolute;top:12px;right:12px;background:#ef4444;color:#fff;font-size:10px;font-weight:700;padding:2px 7px;border-radius:99px;line-height:1.5;"><?= $learning_unread ?> new</span>
        <?php endif; ?>
    </div>
    </a>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px;">

    <!-- Latest Payslip -->
    <div class="card">
        <div class="card-hd"><h3>💰 Latest Payslip</h3><a href="payroll.php" class="btn btn-outline btn-sm">View All</a></div>
        <div class="card-bd">
            <?php if ($ps): ?>
            <div style="font-size:13px;color:var(--sub);margin-bottom:6px;"><?= htmlspecialchars($ps['period_label']) ?> &bull; <?= date('M d, Y', strtotime($ps['pay_date'])) ?></div>
            <div style="font-size:28px;font-family:'Syne',sans-serif;font-weight:800;color:#0f172a;margin-bottom:12px;">₱<?= number_format($ps['net_pay'] ?? 0, 2) ?></div>
            <div style="display:flex;gap:16px;font-size:12.5px;color:var(--sub);">
                <span>Gross: <strong style="color:#0f172a;">₱<?= number_format($ps['gross_pay'] ?? 0, 2) ?></strong></span>
                <span>Deductions: <strong style="color:#dc2626;">₱<?= number_format($ps['total_deductions'] ?? 0, 2) ?></strong></span>
            </div>
            <?php else: ?>
            <div class="empty"><div class="empty-ico">💰</div><p>No payslips yet.</p></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Current Schedule -->
    <div class="card">
        <div class="card-hd"><h3>📆 Current Schedule</h3><a href="schedule.php" class="btn btn-outline btn-sm">Full Schedule</a></div>
        <div class="card-bd">
            <?php if ($sched): ?>
            <div style="font-size:22px;font-family:'Syne',sans-serif;font-weight:800;color:#0f172a;margin-bottom:6px;"><?= htmlspecialchars($sched['shift_name']) ?></div>
            <div style="font-size:14px;color:var(--sub);margin-bottom:8px;">
                <?= date('g:i A', strtotime($sched['start_time'])) ?> – <?= date('g:i A', strtotime($sched['end_time'])) ?>
            </div>
            <div style="font-size:12.5px;color:var(--sub);">
                <?= date('M d', strtotime($sched['week_start'])) ?> – <?= date('M d, Y', strtotime($sched['week_end'])) ?><br>
                Days: <strong style="color:#0f172a;"><?= htmlspecialchars($sched['days_assigned']) ?></strong>
            </div>
            <?php else: ?>
            <div class="empty"><div class="empty-ico">📆</div><p>No schedule assigned yet.</p></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Announcements -->
<div class="card">
    <div class="card-hd"><h3>🔔 Announcements</h3><a href="notifications.php" class="btn btn-outline btn-sm">See All</a></div>
    <div class="card-bd">
        <?php if (empty($anns)): ?>
        <div class="empty"><div class="empty-ico">🔔</div><p>No announcements.</p></div>
        <?php else: ?>
        <?php foreach ($anns as $a): ?>
        <div style="padding:12px 0;border-bottom:1px solid #f1f5f9;display:flex;align-items:flex-start;gap:12px;">
            <?php if ($a['is_pinned']): ?><span style="color:#f59e0b;font-size:16px;" title="Pinned">📌</span><?php else: ?><span style="font-size:16px;">📢</span><?php endif; ?>
            <div>
                <div style="font-size:14px;font-weight:600;color:#0f172a;"><?= htmlspecialchars($a['title']) ?></div>
                <div style="font-size:12.5px;color:var(--sub);margin-top:2px;"><?= htmlspecialchars(substr($a['content'], 0, 120)) ?>...</div>
                <div style="font-size:11.5px;color:#94a3b8;margin-top:4px;"><?= date('M d, Y', strtotime($a['created_at'])) ?></div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<!-- ── My Learning ─────────────────────────────────────────────────────────── -->
<div class="card" id="my-learning">
    <div class="card-hd" style="background:linear-gradient(135deg,#eff6ff 0%,#f0fdf4 100%);border-radius:14px 14px 0 0;">
        <div style="display:flex;align-items:center;gap:10px;">
            <span style="font-size:20px;">📚</span>
            <div>
                <h3 style="margin:0;font-size:15px;">My Learning Materials</h3>
                <div style="font-size:11.5px;color:#64748b;margin-top:1px;">
                    Published by HR — visible to you
                </div>
            </div>
            <?php if ($learning_unread > 0): ?>
            <span style="background:#ef4444;color:#fff;font-size:10px;font-weight:700;padding:3px 8px;border-radius:99px;margin-left:4px;"><?= $learning_unread ?> new</span>
            <?php endif; ?>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
            <?php if ($learning_total > 0):
                $overall_pct = round(($learning_completed / $learning_total) * 100);
                $pct_col = $overall_pct >= 80 ? '#15803d' : ($overall_pct >= 40 ? '#a16207' : '#1d4ed8');
            ?>
            <div style="text-align:right;">
                <div style="font-size:22px;font-weight:800;color:<?= $pct_col ?>;"><?= $overall_pct ?>%</div>
                <div style="font-size:11px;color:#64748b;"><?= $learning_completed ?>/<?= $learning_total ?> completed</div>
            </div>
            <?php else: ?>
            <div style="font-size:12px;color:#94a3b8;">No materials yet</div>
            <?php endif; ?>
            <?php
            // $hr2_base is already built at the top of this file
            $learning_url = $hr2_base . '/modules/learning.php';
            ?>
            <a href="<?= htmlspecialchars($learning_url) ?>" target="_blank"
               style="display:inline-flex;align-items:center;gap:6px;font-size:12.5px;font-weight:700;color:#fff;background:#3b82f6;padding:8px 16px;border-radius:9px;text-decoration:none;white-space:nowrap;flex-shrink:0;">
                📋 View All Materials →
            </a>
        </div>
    </div>

    <?php if ($learning_total > 0): ?>
    <!-- Overall progress bar -->
    <div style="padding:0 22px;">
        <div style="background:#e2e8f0;height:5px;border-radius:0;">
            <div style="width:<?= $overall_pct ?>%;height:100%;background:<?= $overall_pct>=80?'#10b981':($overall_pct>=40?'#f59e0b':'#3b82f6') ?>;transition:width .4s;"></div>
        </div>
    </div>
    <?php endif; ?>

    <div class="card-bd" style="padding-top:<?= $learning_total > 0 ? '16px' : '20px' ?>;">

        <?php if ($learning_total === 0): ?>
        <!-- Empty state -->
        <div class="empty" style="padding:36px 24px;">
            <div class="empty-ico">📚</div>
            <h4>No Learning Materials Yet</h4>
            <p>When HR publishes training materials assigned to you, they will appear here instantly.</p>
        </div>

        <?php else: ?>
        <!-- Material rows -->
        <?php foreach ($learning_items as $idx => $item):
            $ps      = $item['prog_status'];
            $pct     = min(100, max(0, (int)$item['progress_pct']));
            $icon    = $ct_icons[$item['content_type']] ?? '📎';
            $overdue = $item['due_date'] && $ps !== 'completed' && strtotime($item['due_date']) < time();
            $is_last = $idx === count($learning_items) - 1;
        ?>
        <div style="display:flex;align-items:flex-start;gap:14px;padding:14px 0;<?= !$is_last ? 'border-bottom:1px solid #f1f5f9;' : '' ?>">

            <!-- Icon bubble -->
            <div style="width:42px;height:42px;border-radius:11px;background:#f8fafc;border:1.5px solid #e2e8f0;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0;">
                <?= $icon ?>
            </div>

            <!-- Content -->
            <div style="flex:1;min-width:0;">

                <!-- Title row -->
                <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin-bottom:4px;">
                    <span style="font-size:13.5px;font-weight:600;color:#0f172a;line-height:1.3;"><?= htmlspecialchars($item['title']) ?></span>
                    <?php if ($item['is_mandatory']): ?>
                    <span style="background:#fee2e2;color:#dc2626;font-size:10px;font-weight:700;padding:2px 8px;border-radius:99px;white-space:nowrap;">⚠ Mandatory</span>
                    <?php endif; ?>
                    <?php if ($overdue): ?>
                    <span style="background:#fef9c3;color:#92400e;font-size:10px;font-weight:700;padding:2px 8px;border-radius:99px;white-space:nowrap;">Overdue</span>
                    <?php endif; ?>
                </div>

                <!-- Meta: category · type · published date -->
                <div style="font-size:11.5px;color:#94a3b8;margin-bottom:8px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <?php if ($item['cat_name']): ?>
                    <span><?= htmlspecialchars($item['cat_name']) ?></span>
                    <span>·</span>
                    <?php endif; ?>
                    <span><?= ucfirst($item['content_type']) ?></span>
                    <span>·</span>
                    <span>Published <?= date('M d, Y', strtotime($item['publish_date'])) ?></span>
                    <?php if ($item['due_date']): ?>
                    <span>·</span>
                    <span style="color:<?= $overdue ? '#dc2626' : 'inherit' ?>;font-weight:<?= $overdue ? '700' : '400' ?>;">Due <?= date('M d, Y', strtotime($item['due_date'])) ?></span>
                    <?php endif; ?>
                </div>

                <!-- Progress bar + status -->
                <div style="display:flex;align-items:center;gap:10px;">
                    <div style="flex:1;background:#e2e8f0;border-radius:4px;height:6px;overflow:hidden;">
                        <div style="width:<?= $pct ?>%;height:100%;border-radius:4px;background:<?= $ps==='completed'?'#10b981':($pct>0?'#3b82f6':'#cbd5e1') ?>;"></div>
                    </div>
                    <span style="font-size:11px;color:#64748b;width:30px;text-align:right;flex-shrink:0;"><?= $pct ?>%</span>
                    <span style="font-size:11px;font-weight:600;padding:3px 9px;border-radius:99px;background:<?= $ps_bg[$ps]??'#f1f5f9' ?>;color:<?= $ps_text[$ps]??'#64748b' ?>;white-space:nowrap;flex-shrink:0;"><?= $ps_labels[$ps] ?? 'Not Started' ?></span>
                </div>

            </div>

            <!-- Action button -->
            <div style="flex-shrink:0;display:flex;flex-direction:column;align-items:flex-end;gap:6px;">
                <?php if ($ps === 'completed'): ?>
                <span style="font-size:22px;" title="Completed">✅</span>
                <?php elseif ($item['file_path']): ?>
                <a href="<?= htmlspecialchars($hr2_base . '/' . ltrim($item['file_path'], '/')) ?>" target="_blank"
                   style="display:inline-flex;align-items:center;gap:5px;font-size:12px;font-weight:700;color:#fff;background:#3b82f6;padding:7px 14px;border-radius:8px;text-decoration:none;white-space:nowrap;">
                    ▶ Open
                </a>
                <?php else: ?>
                <span style="font-size:11px;color:#94a3b8;font-style:italic;">No file</span>
                <?php endif; ?>
            </div>

        </div>
        <?php endforeach; ?>
        <?php endif; ?>

    </div>
</div>

<?php
$content = ob_get_clean();
echo empLayout('Dashboard', 'dashboard', $content);
?>