<?php
require_once '../includes/db.php';
$page_title = 'Social Recognition';
$base_path = '../';
$db = getDB();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'nominate') {
        $nno = generateNo('NOM', 'recognition_nominations', 'nomination_no');
        $uid = $_SESSION['user_id'];
        $stmt = $db->prepare("INSERT INTO recognition_nominations (nomination_no,employee_id,nominated_by,award_type,custom_award_name,nomination_reason,nomination_date,review_status) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->bind_param('siissss s',
            $nno, $_POST['employee_id'], $uid, $_POST['award_type'],
            $_POST['custom_award_name'], $_POST['nomination_reason'],
            $_POST['nomination_date'], 'pending'
        );
        $stmt->bind_param('siisssss',
            $nno, (int)$_POST['employee_id'], $uid, $_POST['award_type'],
            $_POST['custom_award_name'], $_POST['nomination_reason'],
            $_POST['nomination_date'], 'pending'
        );
        $stmt->execute();
        $msg = 'success:Nomination submitted!';
    }

    if ($action === 'review') {
        $id = (int)$_POST['id'];
        $uid = $_SESSION['user_id'];
        $status = $_POST['review_status'];
        $stmt = $db->prepare("UPDATE recognition_nominations SET review_status=?,reviewed_by=?,reviewed_date=?,hr_comments=?,reward_type=?,reward_certificate=?,reward_bonus=?,reward_incentive=?,announcement_date=? WHERE id=?");
        $cert = isset($_POST['reward_certificate']) ? 1 : 0;
        $bonus = (float)$_POST['reward_bonus'];
        $stmt->bind_param('sissssidsi',
            $status, $uid, date('Y-m-d'), $_POST['hr_comments'],
            $_POST['reward_type'], $cert, $bonus, $_POST['reward_incentive'],
            $_POST['announcement_date'], $id
        );
        $stmt->execute();
        $msg = 'success:Recognition reviewed!';
    }

    if ($action === 'announce') {
        $id = (int)$_POST['id'];
        $db->query("UPDATE recognition_nominations SET announcement_done=1 WHERE id=$id");
        $msg = 'success:Announcement marked as done!';
    }
}

if (isset($_GET['delete'])) {
    $db->query("DELETE FROM recognition_nominations WHERE id=".(int)$_GET['delete']);
    $msg = 'success:Nomination deleted.';
}

$search = $_GET['search'] ?? '';
$where = '1=1';
if ($search) $where .= " AND (e.first_name LIKE '%$search%' OR e.last_name LIKE '%$search%' OR n.nomination_no LIKE '%$search%')";

$nominations = $db->query("SELECT n.*, e.first_name, e.last_name, e.employee_no, e.position, d.dept_name, u.full_name as nom_by_name FROM recognition_nominations n JOIN employees e ON n.employee_id=e.id LEFT JOIN departments d ON e.department_id=d.id LEFT JOIN users u ON n.nominated_by=u.id WHERE $where ORDER BY n.nomination_date DESC");
$nrows = [];
while ($r = $nominations->fetch_assoc()) $nrows[] = $r;

$employees = $db->query("SELECT id, CONCAT(employee_no,' - ',first_name,' ',last_name,' (',position,')') as label FROM employees WHERE status='active' ORDER BY first_name");
$emps = [];
while ($e = $employees->fetch_assoc()) $emps[] = $e;

$counts = ['pending'=>0,'approved'=>0,'rejected'=>0];
foreach ($nrows as $r) { if (isset($counts[$r['review_status']])) $counts[$r['review_status']]++; }

$award_labels = [
    'employee_of_month' => '🏆 Employee of the Month',
    'best_service'      => '⭐ Best Service Award',
    'teamwork_award'    => '🤝 Teamwork Award',
    'excellence_award'  => '🎖️ Excellence Award',
    'custom'            => '🎗️ Custom Award',
];

function nomBadge($s) {
    return ['pending'=>'badge-yellow','approved'=>'badge-green','rejected'=>'badge-red'][$s] ?? 'badge-gray';
}

require_once '../includes/header.php';
if ($msg) { [$t,$txt] = explode(':',$msg,2); echo "<script>document.addEventListener('DOMContentLoaded',()=>showToast('".addslashes($txt)."','$t'));</script>"; }
?>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:24px;">
    <div class="stat-card"><div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg></div><div class="stat-info"><div class="stat-value"><?= count($nrows) ?></div><div class="stat-label">Total Nominations</div></div></div>
    <div class="stat-card orange"><div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div><div class="stat-info"><div class="stat-value"><?= $counts['pending'] ?></div><div class="stat-label">Pending Review</div></div></div>
    <div class="stat-card green"><div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg></div><div class="stat-info"><div class="stat-value"><?= $counts['approved'] ?></div><div class="stat-label">Approved</div></div></div>
    <div class="stat-card red"><div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></div><div class="stat-info"><div class="stat-value"><?= $counts['rejected'] ?></div><div class="stat-label">Rejected</div></div></div>
</div>

<div class="filter-bar">
    <div class="search-wrap">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="text" placeholder="Search employee, nomination ID..." class="table-search" data-target="#nomTable">
    </div>
    <button class="btn btn-primary" onclick="openModal('addNomModal')">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
        Nominate Employee
    </button>
</div>

<!-- Nomination Cards -->
<?php foreach ($nrows as $nom): ?>
<div class="card" style="margin-bottom:18px;">
    <div class="card-header">
        <div>
            <span class="card-title"><?= e($nom['first_name'].' '.$nom['last_name']) ?></span>
            <span class="badge badge-blue" style="margin-left:10px;font-size:13px;"><?= $award_labels[$nom['award_type']] ?? $nom['award_type'] ?></span>
            <?php if ($nom['custom_award_name']): ?>
            <span class="text-muted" style="font-size:12px;margin-left:6px;"><?= e($nom['custom_award_name']) ?></span>
            <?php endif; ?>
        </div>
        <div class="d-flex gap-8">
            <span class="badge <?= nomBadge($nom['review_status']) ?>"><?= ucfirst($nom['review_status']) ?></span>
            <?php if ($nom['announcement_done']): ?>
            <span class="badge badge-green">📢 Announced</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <div class="info-grid">
            <div class="info-item"><div class="info-label">Nom. No.</div><div class="info-value text-blue"><?= e($nom['nomination_no']) ?></div></div>
            <div class="info-item"><div class="info-label">Position</div><div class="info-value"><?= e($nom['position']) ?></div></div>
            <div class="info-item"><div class="info-label">Department</div><div class="info-value"><?= e($nom['dept_name'] ?? '—') ?></div></div>
            <div class="info-item"><div class="info-label">Nominated By</div><div class="info-value"><?= e($nom['nom_by_name'] ?? '—') ?></div></div>
            <div class="info-item"><div class="info-label">Date</div><div class="info-value"><?= date('M d, Y', strtotime($nom['nomination_date'])) ?></div></div>
            <?php if ($nom['review_status'] === 'approved'): ?>
            <div class="info-item"><div class="info-label">Bonus</div><div class="info-value" style="color:var(--success)">₱<?= number_format($nom['reward_bonus'],2) ?></div></div>
            <?php endif; ?>
        </div>
        <div style="margin:12px 0;padding:12px;background:var(--blue-50);border-radius:var(--radius-sm);border-left:3px solid var(--blue-400);">
            <div style="font-size:11px;font-weight:700;color:var(--blue-700);margin-bottom:4px;">NOMINATION REASON</div>
            <div style="font-size:13.5px;color:var(--gray-700);"><?= e($nom['nomination_reason']) ?></div>
        </div>
        <?php if ($nom['review_status'] === 'approved' && $nom['hr_comments']): ?>
        <div style="margin:12px 0;padding:12px;background:var(--success-light);border-radius:var(--radius-sm);border-left:3px solid var(--success);">
            <div style="font-size:11px;font-weight:700;color:var(--success);margin-bottom:4px;">HR COMMENTS</div>
            <div style="font-size:13.5px;"><?= e($nom['hr_comments']) ?></div>
        </div>
        <?php endif; ?>
        <div class="d-flex gap-8" style="margin-top:12px;flex-wrap:wrap;">
            <?php if ($nom['review_status'] === 'pending'): ?>
            <button class="btn btn-primary btn-sm" onclick='openReviewModal(<?= json_encode($nom) ?>)'>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><polyline points="20 6 9 17 4 12"/></svg>
                Review & Approve
            </button>
            <?php endif; ?>
            <?php if ($nom['review_status'] === 'approved' && !$nom['announcement_done']): ?>
            <form method="POST" style="display:inline">
                <input type="hidden" name="action" value="announce">
                <input type="hidden" name="id" value="<?= $nom['id'] ?>">
                <button type="submit" class="btn btn-success btn-sm">📢 Mark Announced</button>
            </form>
            <?php endif; ?>
            <button class="btn btn-danger btn-sm" onclick="confirmDelete('?delete=<?= $nom['id'] ?>')">Delete</button>
        </div>
    </div>
</div>
<?php endforeach;

if (empty($nrows)): ?>
<div class="card">
    <div class="card-body">
        <div class="empty-state">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
            <h3>No nominations yet</h3><p>Nominate a deserving employee for recognition!</p>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Process Flow -->
<div class="card">
    <div class="card-header"><span class="card-title">Process Flow — Social Recognition</span></div>
    <div class="card-body">
        <div class="steps-list">
            <?php $steps=[['Recognition Nomination','Supervisor nominates employee.'],['Review','HR reviews nomination.'],['Award Approval','Manager approves recognition.'],['Announcement','Employee of the Month / Best Service Award.'],['Reward','Certificate / Bonus / Incentive.']];
            foreach ($steps as $i=>[$t,$d]): ?>
            <div class="step-item"><div class="step-num done"><?= $i+1 ?></div><div class="step-content"><div class="step-title"><?= $t ?></div><div class="step-desc"><?= $d ?></div></div></div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- NOMINATE MODAL -->
<div class="modal" id="addNomModal">
    <div class="modal-header"><span class="modal-title">Nominate Employee</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="nominate">
    <div class="modal-body">
        <div class="form-grid">
            <div class="form-group full"><label>Employee *</label>
                <select name="employee_id" required><option value="">Select Employee...</option>
                <?php foreach ($emps as $e): ?><option value="<?= $e['id'] ?>"><?= e($e['label']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label>Award Type *</label>
                <select name="award_type" required id="awardTypeSelect" onchange="toggleCustomAward(this)">
                    <?php foreach ($award_labels as $k=>$l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" id="customAwardWrap" style="display:none;">
                <label>Custom Award Name</label>
                <input type="text" name="custom_award_name" placeholder="Enter award name...">
            </div>
            <div class="form-group"><label>Nomination Date *</label><input type="date" name="nomination_date" required value="<?= date('Y-m-d') ?>"></div>
            <div class="form-group full"><label>Reason for Nomination *</label><textarea name="nomination_reason" rows="4" required placeholder="Describe why this employee deserves recognition..."></textarea></div>
        </div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-primary">Submit Nomination</button>
    </div>
    </form>
</div>

<!-- REVIEW MODAL -->
<div class="modal" id="reviewNomModal">
    <div class="modal-header"><span class="modal-title">Review Nomination</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="review">
    <input type="hidden" name="id" id="rn_id">
    <div class="modal-body">
        <div id="rn_info" style="padding:14px;background:var(--blue-50);border-radius:var(--radius-sm);margin-bottom:16px;font-size:13.5px;"></div>
        <div class="form-grid">
            <div class="form-group"><label>Decision *</label>
                <select name="review_status" required><option value="approved">Approve</option><option value="rejected">Reject</option></select>
            </div>
            <div class="form-group"><label>Announcement Date</label><input type="date" name="announcement_date"></div>
            <div class="form-group full"><label>HR Comments</label><textarea name="hr_comments" rows="3"></textarea></div>
            <div class="form-group"><label>Reward Type</label><input type="text" name="reward_type" placeholder="e.g. Cash + Certificate"></div>
            <div class="form-group"><label>Bonus Amount (₱)</label><input type="number" name="reward_bonus" step="0.01" value="0"></div>
            <div class="form-group"><label>Other Incentive</label><input type="text" name="reward_incentive" placeholder="e.g. Gift voucher, Day-off..."></div>
            <div class="form-group">
                <label>&nbsp;</label>
                <div class="check-item">
                    <input type="checkbox" name="reward_certificate" id="cert_check">
                    <label for="cert_check">Issue Certificate</label>
                </div>
            </div>
        </div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-success">Submit Review</button>
    </div>
    </form>
</div>

<script>
function toggleCustomAward(sel) {
    document.getElementById('customAwardWrap').style.display = sel.value === 'custom' ? 'block' : 'none';
}

function openReviewModal(nom) {
    document.getElementById('rn_id').value = nom.id;
    document.getElementById('rn_info').innerHTML =
        '<strong>' + nom.first_name + ' ' + nom.last_name + '</strong> — ' + nom.nomination_no +
        '<br><em>' + nom.nomination_reason + '</em>';
    openModal('reviewNomModal');
}
</script>

<?php require_once '../includes/footer.php'; ?>