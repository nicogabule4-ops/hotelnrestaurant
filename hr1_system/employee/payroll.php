// hr1_system employee payroll.php

<?php
require_once '_auth.php';
requireEmployee();
$db = empDB(); $eid = empId();

$slips_res = $db->query("SELECT ps.*, pp.period_label, pp.start_date, pp.end_date, pp.pay_date FROM payslips ps JOIN payroll_periods pp ON pp.id=ps.period_id WHERE ps.employee_id=$eid ORDER BY pp.pay_date DESC");
$slips = []; while ($r = $slips_res->fetch_assoc()) $slips[] = $r;

$selected = null;
if (!empty($_GET['id'])) {
    $pid = (int)$_GET['id'];
    foreach ($slips as $s) { if ($s['id'] === $pid) { $selected = $s; break; } }
}
if (!$selected && !empty($slips)) $selected = $slips[0];

ob_start(); ?>

<div style="display:grid;grid-template-columns:260px 1fr;gap:20px;">

    <!-- Payslip list -->
    <div class="card" style="height:fit-content;">
        <div class="card-hd"><h3>💰 Payslips</h3></div>
        <div style="padding:8px;">
            <?php if (empty($slips)): ?>
            <div class="empty"><div class="empty-ico">💰</div><p>No payslips yet.</p></div>
            <?php else: foreach ($slips as $s): ?>
            <a href="?id=<?= $s['id'] ?>" style="display:block;padding:12px;border-radius:9px;margin-bottom:4px;text-decoration:none;background:<?= ($selected && $selected['id']===$s['id'])?'#eff6ff':'transparent' ?>;border:1.5px solid <?= ($selected && $selected['id']===$s['id'])?'#bfdbfe':'transparent' ?>;transition:.15s;">
                <div style="font-size:13.5px;font-weight:600;color:#0f172a;"><?= htmlspecialchars($s['period_label']) ?></div>
                <div style="font-size:12px;color:var(--sub);margin-top:2px;"><?= date('M d, Y', strtotime($s['pay_date'])) ?></div>
                <div style="font-size:14px;font-weight:700;color:#1d4ed8;margin-top:4px;">₱<?= number_format($s['net_pay'] ?? 0, 2) ?></div>
            </a>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <!-- Payslip Detail -->
    <div>
        <?php if ($selected): ?>
        <div class="card">
            <div class="card-hd">
                <h3>Payslip — <?= htmlspecialchars($selected['period_label']) ?></h3>
                <span class="badge badge-green">Pay Date: <?= date('M d, Y', strtotime($selected['pay_date'])) ?></span>
            </div>
            <div class="card-bd">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:28px;">
                    <!-- Earnings -->
                    <div>
                        <div style="font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--sub);margin-bottom:12px;">Earnings</div>
                        <?php $items = [
                            'Basic Pay'    => $selected['basic_pay'],
                            'Overtime Pay' => $selected['overtime_pay'],
                            'Allowances'   => $selected['allowances'],
                            'Bonuses'      => $selected['bonuses'],
                        ]; foreach ($items as $lbl => $amt): if ($amt > 0): ?>
                        <div style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:13.5px;">
                            <span style="color:var(--sub);"><?= $lbl ?></span>
                            <span style="font-weight:600;color:#0f172a;">₱<?= number_format($amt, 2) ?></span>
                        </div>
                        <?php endif; endforeach; ?>
                        <div style="display:flex;justify-content:space-between;padding:10px 0;font-size:14px;">
                            <span style="font-weight:700;color:#0f172a;">Gross Pay</span>
                            <span style="font-weight:800;color:#15803d;font-family:'Syne',sans-serif;">₱<?= number_format($selected['gross_pay'] ?? 0, 2) ?></span>
                        </div>
                    </div>

                    <!-- Deductions -->
                    <div>
                        <div style="font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--sub);margin-bottom:12px;">Deductions</div>
                        <?php $deds = [
                            'SSS'              => $selected['sss_contribution'],
                            'PhilHealth'       => $selected['philhealth'],
                            'Pag-IBIG'         => $selected['pagibig'],
                            'Withholding Tax'  => $selected['tax'],
                            'Other Deductions' => $selected['other_deductions'],
                        ]; foreach ($deds as $lbl => $amt): if ($amt > 0): ?>
                        <div style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f1f5f9;font-size:13.5px;">
                            <span style="color:var(--sub);"><?= $lbl ?></span>
                            <span style="font-weight:600;color:#dc2626;">₱<?= number_format($amt, 2) ?></span>
                        </div>
                        <?php endif; endforeach; ?>
                        <div style="display:flex;justify-content:space-between;padding:10px 0;font-size:14px;">
                            <span style="font-weight:700;color:#0f172a;">Total Deductions</span>
                            <span style="font-weight:800;color:#dc2626;font-family:'Syne',sans-serif;">₱<?= number_format($selected['total_deductions'] ?? 0, 2) ?></span>
                        </div>
                    </div>
                </div>

                <!-- Net Pay -->
                <div style="margin-top:20px;padding:20px;background:linear-gradient(135deg,#eff6ff,#f0fdf4);border-radius:12px;border:1px solid #bfdbfe;display:flex;justify-content:space-between;align-items:center;">
                    <div>
                        <div style="font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#1d4ed8;">Net Pay</div>
                        <div style="font-size:11.5px;color:var(--sub);margin-top:2px;">Period: <?= date('M d', strtotime($selected['start_date'])) ?> – <?= date('M d, Y', strtotime($selected['end_date'])) ?></div>
                    </div>
                    <div style="font-family:'Syne',sans-serif;font-size:32px;font-weight:800;color:#15803d;">₱<?= number_format($selected['net_pay'] ?? 0, 2) ?></div>
                </div>

                <?php if ($selected['notes'] ?? ''): ?>
                <div class="alert alert-info" style="margin-top:16px;"><?= htmlspecialchars($selected['notes']) ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php else: ?>
        <div class="card"><div class="empty"><div class="empty-ico">💰</div><h4>No payslips yet</h4><p>Payslips will appear here once payroll is processed.</p></div></div>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();
echo empLayout('Payroll & Payslips', 'payroll', $content);
?>
