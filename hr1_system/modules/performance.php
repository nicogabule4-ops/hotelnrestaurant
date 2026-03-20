<?php
require_once '../includes/db.php';
$page_title = 'Performance Management';
$base_path = '../';
$db = getDB();

$db->query("CREATE TABLE IF NOT EXISTS performance_evaluations (
    evaluation_id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    evaluation_period ENUM('30_day','60_day','90_day','6_month','annual') DEFAULT '90_day',
    evaluation_date DATE DEFAULT NULL,
    overall_score DECIMAL(4,2) DEFAULT 0,
    evaluation_status ENUM('pending','in_progress','completed','cancelled') DEFAULT 'pending',
    review_no VARCHAR(30),
    probation_start DATE,
    probation_end DATE,
    probation_months INT DEFAULT 3,
    decision ENUM('pending','regularization','extend_probation','termination') DEFAULT 'pending',
    decision_date DATE DEFAULT NULL,
    hr_notes TEXT,
    created_at DATETIME DEFAULT NOW(),
    auto_created TINYINT(1) DEFAULT 0,
    FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
)");
$db->query("CREATE TABLE IF NOT EXISTS evaluation_criteria (
    criteria_id INT AUTO_INCREMENT PRIMARY KEY,
    criteria_name VARCHAR(100) NOT NULL,
    criteria_description TEXT,
    max_score DECIMAL(4,2) DEFAULT 10,
    weight DECIMAL(4,2) DEFAULT 1,
    is_active TINYINT(1) DEFAULT 1,
    sort_order INT DEFAULT 0
)");
$db->query("CREATE TABLE IF NOT EXISTS manager_feedback (
    feedback_id INT AUTO_INCREMENT PRIMARY KEY,
    evaluation_id INT NOT NULL,
    manager_id INT NOT NULL,
    criteria_id INT NOT NULL,
    rating DECIMAL(4,2) DEFAULT 0,
    comments TEXT,
    improvement_suggestions TEXT,
    created_at DATETIME DEFAULT NOW(),
    FOREIGN KEY (evaluation_id) REFERENCES performance_evaluations(evaluation_id) ON DELETE CASCADE
)");
$db->query("CREATE TABLE IF NOT EXISTS performance_decisions (
    decision_id INT AUTO_INCREMENT PRIMARY KEY,
    evaluation_id INT NOT NULL,
    decided_by INT,
    decision ENUM('regularization','extend_probation','termination','pending') DEFAULT 'pending',
    decision_date DATE,
    effective_date DATE,
    remarks TEXT,
    created_at DATETIME DEFAULT NOW(),
    FOREIGN KEY (evaluation_id) REFERENCES performance_evaluations(evaluation_id) ON DELETE CASCADE
)");

$chk = $db->query("SELECT COUNT(*) as c FROM evaluation_criteria")->fetch_assoc();
if ($chk['c'] == 0) {
    $defaults = [
        ['Job Performance','Quality and quantity of work output',10,1.5,1],
        ['Attendance & Punctuality','Consistency in reporting to work on time',10,1.2,2],
        ['Communication Skills','Written and verbal communication effectiveness',10,1.0,3],
        ['Teamwork & Collaboration','Ability to work cooperatively with others',10,1.0,4],
        ['Productivity','Efficient completion of assigned tasks',10,1.2,5],
        ['Adaptability','Ability to adjust to changes and new situations',10,0.8,6],
    ];
    foreach ($defaults as [$n,$d,$m,$w,$s]) {
        $db->query("INSERT INTO evaluation_criteria (criteria_name,criteria_description,max_score,weight,is_active,sort_order) VALUES ('$n','$d',$m,$w,1,$s)");
    }
}

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_evaluation') {
        $rev_no = 'EVAL-'.date('Y').'-'.str_pad(mt_rand(1,9999),4,'0',STR_PAD_LEFT);
        $eid=$_POST['employee_id']; $period=$db->real_escape_string($_POST['evaluation_period']);
        $pstart=$db->real_escape_string($_POST['probation_start']); $pend=$db->real_escape_string($_POST['probation_end']);
        $pmon=(int)$_POST['probation_months']; $status=$db->real_escape_string($_POST['evaluation_status']);
        $decision=$db->real_escape_string($_POST['decision']??'pending');
        $edate=$db->real_escape_string($_POST['evaluation_date']??date('Y-m-d'));
        $hr_notes=$db->real_escape_string($_POST['hr_notes']??''); $rno=$db->real_escape_string($rev_no);
        $db->query("INSERT INTO performance_evaluations (review_no,employee_id,evaluation_period,evaluation_date,probation_start,probation_end,probation_months,evaluation_status,decision,hr_notes) VALUES ('$rno',$eid,'$period','$edate','$pstart','$pend',$pmon,'$status','$decision','$hr_notes')");
        $msg = 'success:Evaluation record created successfully!';
    }

    if ($action === 'save_feedback') {
        $eval_id=(int)$_POST['evaluation_id']; $mgr_id=(int)($_SESSION['user_id']??1);
        $comments=$db->real_escape_string($_POST['overall_comments']??'');
        $improve=$db->real_escape_string($_POST['improvement_suggestions']??'');
        $criteria_ids=$_POST['criteria_id']??[]; $ratings=$_POST['rating']??[]; $crit_comments=$_POST['criteria_comments']??[];
        $db->query("DELETE FROM manager_feedback WHERE evaluation_id=$eval_id AND manager_id=$mgr_id");
        $total_weighted=0; $total_weight=0;
        foreach ($criteria_ids as $i=>$cid) {
            $cid=(int)$cid; $rat=min(10,max(0,(float)($ratings[$i]??0)));
            $cc=$db->real_escape_string($crit_comments[$i]??'');
            $db->query("INSERT INTO manager_feedback (evaluation_id,manager_id,criteria_id,rating,comments,improvement_suggestions) VALUES ($eval_id,$mgr_id,$cid,$rat,'$cc','$improve')");
            $cw=$db->query("SELECT weight FROM evaluation_criteria WHERE criteria_id=$cid")->fetch_assoc();
            $w=$cw?(float)$cw['weight']:1; $total_weighted+=$rat*$w; $total_weight+=$w;
        }
        $overall=$total_weight>0?round($total_weighted/$total_weight,2):0;
        $new_status=$db->real_escape_string($_POST['evaluation_status']??'in_progress');
        $new_decision=$db->real_escape_string($_POST['decision']??'pending');
        $decision_date=!empty($_POST['decision_date'])?"'".$db->real_escape_string($_POST['decision_date'])."'":'NULL';
        $db->query("UPDATE performance_evaluations SET overall_score=$overall,evaluation_status='$new_status',decision='$new_decision',decision_date=$decision_date,hr_notes='$comments' WHERE evaluation_id=$eval_id");
        if ($new_decision!=='pending') {
            $eff=!empty($_POST['effective_date'])?"'".$db->real_escape_string($_POST['effective_date'])."'":'NULL';
            $remarks=$db->real_escape_string($_POST['hr_notes']??$comments);
            $db->query("INSERT INTO performance_decisions (evaluation_id,decided_by,decision,decision_date,effective_date,remarks) VALUES ($eval_id,$mgr_id,'$new_decision',$decision_date,$eff,'$remarks')");
        }
        $msg = 'success:Evaluation scores saved!';
    }

    if ($action === 'edit_evaluation') {
        $id=(int)$_POST['evaluation_id'];
        $pstart=$db->real_escape_string($_POST['probation_start']); $pend=$db->real_escape_string($_POST['probation_end']);
        $pmon=(int)$_POST['probation_months']; $status=$db->real_escape_string($_POST['evaluation_status']);
        $decision=$db->real_escape_string($_POST['decision']); $edate=$db->real_escape_string($_POST['evaluation_date']);
        $hr_notes=$db->real_escape_string($_POST['hr_notes']??'');
        $dd=!empty($_POST['decision_date'])?"'".$db->real_escape_string($_POST['decision_date'])."'":'NULL';
        $period=$db->real_escape_string($_POST['evaluation_period']);
        $db->query("UPDATE performance_evaluations SET evaluation_period='$period',evaluation_date='$edate',probation_start='$pstart',probation_end='$pend',probation_months=$pmon,evaluation_status='$status',decision='$decision',decision_date=$dd,hr_notes='$hr_notes' WHERE evaluation_id=$id");
        $msg = 'success:Evaluation updated!';
    }

    if ($action === 'save_criteria') {
        $cid=(int)($_POST['criteria_id']??0); $name=$db->real_escape_string($_POST['criteria_name']);
        $desc=$db->real_escape_string($_POST['criteria_description']??''); $weight=(float)$_POST['weight'];
        $active=isset($_POST['is_active'])?1:0;
        if ($cid>0) {
            $db->query("UPDATE evaluation_criteria SET criteria_name='$name',criteria_description='$desc',weight=$weight,is_active=$active WHERE criteria_id=$cid");
        } else {
            $db->query("INSERT INTO evaluation_criteria (criteria_name,criteria_description,weight,is_active) VALUES ('$name','$desc',$weight,$active)");
        }
        $msg = 'success:Criteria saved!';
    }

    if ($action === 'delete_evaluation') {
        $id=(int)$_POST['evaluation_id'];
        $db->query("DELETE FROM performance_evaluations WHERE evaluation_id=$id");
        $msg = 'success:Evaluation deleted.';
    }
}

$search=$_GET['search']??''; $filter_status=$_GET['filter_status']??'';
$filter_period=$_GET['filter_period']??''; $filter_decision=$_GET['filter_decision']??'';
$where_parts=["1=1"];
if ($search) { $s=$db->real_escape_string($search); $where_parts[]="(e.first_name LIKE '%$s%' OR e.last_name LIKE '%$s%' OR pe.review_no LIKE '%$s%' OR e.employee_no LIKE '%$s%')"; }
if ($filter_status)   $where_parts[]="pe.evaluation_status='".$db->real_escape_string($filter_status)."'";
if ($filter_period)   $where_parts[]="pe.evaluation_period='".$db->real_escape_string($filter_period)."'";
if ($filter_decision) $where_parts[]="pe.decision='".$db->real_escape_string($filter_decision)."'";
$where_sql=implode(' AND ',$where_parts);

$eval_result=$db->query("SELECT pe.*,e.first_name,e.last_name,e.employee_no,e.position,e.date_hired,d.dept_name,u.full_name as reviewer_name,(SELECT COUNT(*) FROM manager_feedback mf WHERE mf.evaluation_id=pe.evaluation_id) as feedback_count FROM performance_evaluations pe JOIN employees e ON pe.employee_id=e.id LEFT JOIN departments d ON e.department_id=d.id LEFT JOIN users u ON pe.created_at IS NOT NULL AND u.id=(SELECT decided_by FROM performance_decisions pd WHERE pd.evaluation_id=pe.evaluation_id ORDER BY pd.created_at DESC LIMIT 1) WHERE $where_sql ORDER BY pe.created_at DESC");
$evals=$eval_result?$eval_result->fetch_all(MYSQLI_ASSOC):[];

$emp_result=$db->query("SELECT id,employee_no,first_name,last_name,position,department_id FROM employees WHERE status='active' ORDER BY first_name");
$employees=$emp_result?$emp_result->fetch_all(MYSQLI_ASSOC):[];

$crit_result=$db->query("SELECT * FROM evaluation_criteria ORDER BY is_active DESC,sort_order ASC,criteria_id ASC");
$criteria=$crit_result?$crit_result->fetch_all(MYSQLI_ASSOC):[];
$active_criteria=array_filter($criteria,fn($c)=>$c['is_active']);

$stats=['total'=>count($evals),'pending'=>count(array_filter($evals,fn($r)=>$r['evaluation_status']==='pending')),'in_progress'=>count(array_filter($evals,fn($r)=>$r['evaluation_status']==='in_progress')),'completed'=>count(array_filter($evals,fn($r)=>$r['evaluation_status']==='completed')),'regularized'=>count(array_filter($evals,fn($r)=>$r['decision']==='regularization')),'terminated'=>count(array_filter($evals,fn($r)=>$r['decision']==='termination')),'extended'=>count(array_filter($evals,fn($r)=>$r['decision']==='extend_probation'))];

$upcoming=array_filter($evals,function($r){
    if (!$r['probation_end']||$r['evaluation_status']==='completed') return false;
    $days=(strtotime($r['probation_end'])-time())/86400;
    return $days>=0&&$days<=14;
});

function statusBadge($s){return['pending'=>'badge-gray','in_progress'=>'badge-yellow','completed'=>'badge-green','cancelled'=>'badge-red'][$s]??'badge-gray';}
function decisionBadge($d){return['regularization'=>'badge-green','extend_probation'=>'badge-yellow','termination'=>'badge-red','pending'=>'badge-gray'][$d]??'badge-gray';}
// ── FIX: original had emoji 😎 instead of number 8, causing parse error on line 248 ──
function scoreColor($s){
    if ($s >= 8) return 'var(--success)';
    if ($s >= 6) return 'var(--warning)';
    return 'var(--danger)';
}
function periodLabel($p){return['30_day'=>'30-Day','60_day'=>'60-Day','90_day'=>'90-Day','6_month'=>'6-Month','annual'=>'Annual'][$p]??$p;}

require_once '../includes/header.php';
if ($msg){[$t,$txt]=explode(':',$msg,2);echo "<script>document.addEventListener('DOMContentLoaded',()=>showToast('".addslashes($txt)."','$t'));</script>";}
?>
<style>
.perf-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:14px;margin-bottom:24px;}
.perf-stat{background:#fff;border-radius:10px;padding:16px 18px;border:1px solid #e2e8f0;box-shadow:0 1px 4px rgba(0,0,0,.05);display:flex;flex-direction:column;gap:4px;position:relative;overflow:hidden;}
.perf-stat::before{content:'';position:absolute;top:0;left:0;right:0;height:3px;background:var(--blue-500);}
.perf-stat.green::before{background:var(--success);}.perf-stat.orange::before{background:var(--warning);}.perf-stat.red::before{background:var(--danger);}
.perf-stat .ps-val{font-size:26px;font-weight:800;color:#1e293b;line-height:1;}.perf-stat .ps-label{font-size:11px;color:#6b7280;font-weight:500;}
.perf-stat .ps-icon{position:absolute;right:14px;top:50%;transform:translateY(-50%);font-size:22px;opacity:.15;}
.eval-table{width:100%;border-collapse:collapse;font-size:12.5px;}
.eval-table th{padding:9px 10px;background:#f8fafc;font-size:10.5px;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.4px;border-bottom:2px solid #e2e8f0;white-space:nowrap;}
.eval-table td{padding:10px 10px;border-bottom:1px solid #f1f5f9;color:#374151;vertical-align:middle;}
.eval-table tr:hover td{background:#f8fafc;}
.big-score{font-size:22px;font-weight:800;line-height:1;}
.upcoming-alert{background:#fff7ed;border:1px solid #fed7aa;border-radius:10px;padding:14px 18px;margin-bottom:20px;display:flex;align-items:flex-start;gap:12px;}
.upcoming-alert .ua-icon{font-size:22px;flex-shrink:0;margin-top:1px;}
.upcoming-alert .ua-list{display:flex;flex-direction:column;gap:4px;margin-top:6px;}
.upcoming-alert .ua-item{font-size:12px;color:#92400e;display:flex;align-items:center;gap:6px;}
.criteria-eval-row{display:grid;grid-template-columns:1fr 120px;gap:12px;align-items:start;padding:12px 0;border-bottom:1px solid #f1f5f9;}
.criteria-eval-row:last-child{border-bottom:none;}
.crit-info .crit-name{font-weight:600;font-size:13px;color:#1e293b;}.crit-info .crit-desc{font-size:11.5px;color:#6b7280;margin-top:2px;}
.crit-score-input{display:flex;flex-direction:column;gap:5px;align-items:flex-end;}
.score-live-bar{height:5px;background:#e2e8f0;border-radius:4px;overflow:hidden;width:100%;}
.score-live-fill{height:100%;transition:width .2s,background .2s;border-radius:4px;}
.crit-table{width:100%;border-collapse:collapse;font-size:13px;}
.crit-table th{padding:8px 12px;background:#f8fafc;font-weight:600;font-size:11px;text-transform:uppercase;letter-spacing:.4px;border-bottom:2px solid #e2e8f0;color:#374151;}
.crit-table td{padding:10px 12px;border-bottom:1px solid #f1f5f9;vertical-align:middle;}
.perf-tabs{display:flex;gap:0;border-bottom:2px solid #e2e8f0;margin-bottom:20px;}
.perf-tab{padding:9px 18px;border:none;background:none;font-size:13px;font-weight:500;color:#6b7280;cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-2px;white-space:nowrap;transition:all .2s;}
.perf-tab.active,.perf-tab:hover{color:#3b82f6;border-bottom-color:#3b82f6;}
.perf-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin-bottom:16px;}
.perf-filter input,.perf-filter select{padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:12.5px;height:34px;box-sizing:border-box;}
.perf-filter input{flex:1 1 180px;min-width:0;}.perf-filter select{flex:0 1 140px;}
@media print{.no-print{display:none!important;}}
</style>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
    <div>
        <h1 style="font-size:22px;font-weight:700;color:#1e293b;margin-bottom:3px;">Performance Management</h1>
        <p style="font-size:13px;color:#6b7280;">Probation evaluation, performance tracking and HR decision management</p>
    </div>
    <div class="no-print" style="display:flex;gap:8px;">
        <button class="btn btn-outline btn-sm" onclick="document.getElementById('criteriaTab').click()">⚙ Manage Criteria</button>
        <button class="btn btn-primary" onclick="openModal('addEvalModal')">+ New Evaluation</button>
    </div>
</div>

<div class="perf-stats">
    <div class="perf-stat"><span class="ps-val"><?= $stats['total'] ?></span><span class="ps-label">Total Evaluations</span><span class="ps-icon">📋</span></div>
    <div class="perf-stat orange"><span class="ps-val"><?= $stats['pending']+$stats['in_progress'] ?></span><span class="ps-label">Active / Pending</span><span class="ps-icon">⏳</span></div>
    <div class="perf-stat green"><span class="ps-val"><?= $stats['completed'] ?></span><span class="ps-label">Completed</span><span class="ps-icon">✅</span></div>
    <div class="perf-stat green" style="--success:#10b981;"><span class="ps-val" style="color:var(--success);"><?= $stats['regularized'] ?></span><span class="ps-label">Regularized</span><span class="ps-icon">⭐</span></div>
    <div class="perf-stat orange"><span class="ps-val" style="color:var(--warning);"><?= $stats['extended'] ?></span><span class="ps-label">Extended</span><span class="ps-icon">🔄</span></div>
    <div class="perf-stat red"><span class="ps-val" style="color:var(--danger);"><?= $stats['terminated'] ?></span><span class="ps-label">Terminated</span><span class="ps-icon">❌</span></div>
</div>

<?php if (!empty($upcoming)): ?>
<div class="upcoming-alert no-print">
    <div class="ua-icon">⚠️</div>
    <div>
        <strong style="font-size:13px;color:#92400e;">Upcoming Probation Deadlines (next 14 days)</strong>
        <div class="ua-list">
            <?php foreach ($upcoming as $u): $days_left=ceil((strtotime($u['probation_end'])-time())/86400); ?>
            <div class="ua-item">
                <span>📌</span>
                <strong><?= htmlspecialchars($u['first_name'].' '.$u['last_name']) ?></strong>
                — <?= htmlspecialchars($u['position']) ?>
                — probation ends <strong><?= date('M d, Y',strtotime($u['probation_end'])) ?></strong>
                (<strong><?= $days_left ?> day<?= $days_left!=1?'s':'' ?></strong> left)
                <button class="btn btn-warning btn-sm" style="font-size:11px;padding:2px 8px;margin-left:6px;"
                    onclick="openEvaluateModal(<?= $u['evaluation_id'] ?>,<?= htmlspecialchars(json_encode($u)) ?>)">Evaluate Now</button>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="perf-tabs no-print">
    <button class="perf-tab active" onclick="switchTab('evaluations',this)">Evaluations</button>
    <button class="perf-tab" onclick="switchTab('process',this)">Process Flow</button>
    <button class="perf-tab" id="criteriaTab" onclick="switchTab('criteria',this)">Evaluation Criteria</button>
</div>

<!-- TAB: EVALUATIONS -->
<div id="tab-evaluations">
    <form method="GET" class="perf-filter no-print">
        <input type="text" name="search" placeholder="Search employee, review ID…" value="<?= htmlspecialchars($search) ?>">
        <select name="filter_status">
            <option value="">All Statuses</option>
            <option value="pending" <?= $filter_status==='pending'?'selected':'' ?>>Pending</option>
            <option value="in_progress" <?= $filter_status==='in_progress'?'selected':'' ?>>In Progress</option>
            <option value="completed" <?= $filter_status==='completed'?'selected':'' ?>>Completed</option>
        </select>
        <select name="filter_period">
            <option value="">All Periods</option>
            <option value="30_day" <?= $filter_period==='30_day'?'selected':'' ?>>30-Day</option>
            <option value="60_day" <?= $filter_period==='60_day'?'selected':'' ?>>60-Day</option>
            <option value="90_day" <?= $filter_period==='90_day'?'selected':'' ?>>90-Day</option>
            <option value="6_month" <?= $filter_period==='6_month'?'selected':'' ?>>6-Month</option>
            <option value="annual" <?= $filter_period==='annual'?'selected':'' ?>>Annual</option>
        </select>
        <select name="filter_decision">
            <option value="">All Decisions</option>
            <option value="pending" <?= $filter_decision==='pending'?'selected':'' ?>>Pending</option>
            <option value="regularization" <?= $filter_decision==='regularization'?'selected':'' ?>>Regularization</option>
            <option value="extend_probation" <?= $filter_decision==='extend_probation'?'selected':'' ?>>Extend Probation</option>
            <option value="termination" <?= $filter_decision==='termination'?'selected':'' ?>>Termination</option>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        <a href="performance.php" class="btn btn-outline btn-sm">Clear</a>
        <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">🖨 Print</button>
    </form>
    <div class="card" id="evalTableWrap">
        <div class="card-header no-print"><span class="card-title">Performance Evaluations</span><span style="font-size:12px;color:#6b7280;"><?= count($evals) ?> record(s)</span></div>
        <div class="table-wrapper">
            <table class="eval-table">
                <thead><tr><th>Review No.</th><th>Employee</th><th>Department</th><th>Period</th><th>Probation Dates</th><th>Overall Score</th><th>Status</th><th>Decision</th><th class="no-print">Actions</th></tr></thead>
                <tbody>
                <?php if (empty($evals)): ?>
                <tr><td colspan="9"><div class="empty-state"><h3>No evaluations found</h3><p>Create a new evaluation or adjust your filters.</p></div></td></tr>
                <?php else: foreach ($evals as $ev): ?>
                <tr>
                    <td><span class="fw-600 text-blue" style="font-size:12px;"><?= htmlspecialchars($ev['review_no']??'—') ?></span></td>
                    <td><span class="fw-600" style="font-size:12.5px;"><?= htmlspecialchars($ev['first_name'].' '.$ev['last_name']) ?></span><br><small class="text-muted"><?= htmlspecialchars($ev['employee_no']??'') ?> | <?= htmlspecialchars($ev['position']??'') ?></small></td>
                    <td style="font-size:12px;"><?= htmlspecialchars($ev['dept_name']??'—') ?></td>
                    <td><span class="badge badge-blue" style="font-size:10.5px;"><?= periodLabel($ev['evaluation_period']) ?></span></td>
                    <td style="font-size:11.5px;color:#6b7280;"><?= $ev['probation_start']?date('M d',strtotime($ev['probation_start'])):'—' ?><?= $ev['probation_end']?' – '.date('M d, Y',strtotime($ev['probation_end'])):'' ?><br><small><?= $ev['probation_months'] ?> month<?= $ev['probation_months']!=1?'s':'' ?></small></td>
                    <td style="text-align:center;">
                        <?php if ($ev['overall_score']>0): ?>
                            <span class="big-score" style="color:<?= scoreColor($ev['overall_score']) ?>;font-size:18px;"><?= number_format($ev['overall_score'],1) ?></span>
                            <small class="text-muted" style="display:block;font-size:10px;">/10 (<?= $ev['feedback_count'] ?> rating<?= $ev['feedback_count']!=1?'s':'' ?>)</small>
                        <?php else: ?><span style="color:#9ca3af;font-size:12px;">Not rated</span><?php endif; ?>
                    </td>
                    <td><span class="badge <?= statusBadge($ev['evaluation_status']) ?>" style="font-size:10.5px;"><?= ucfirst(str_replace('_',' ',$ev['evaluation_status'])) ?></span></td>
                    <td><span class="badge <?= decisionBadge($ev['decision']) ?>" style="font-size:10.5px;"><?= ucfirst(str_replace('_',' ',$ev['decision'])) ?></span></td>
                    <td class="no-print">
                        <div style="display:flex;gap:4px;flex-wrap:wrap;">
                            <button class="btn btn-primary btn-sm" style="font-size:11px;padding:4px 9px;" onclick="openEvaluateModal(<?= $ev['evaluation_id'] ?>,<?= htmlspecialchars(json_encode($ev)) ?>)">Evaluate</button>
                            <button class="btn btn-outline btn-sm" style="font-size:11px;padding:4px 9px;" onclick="openEditModal(<?= htmlspecialchars(json_encode($ev)) ?>)">Edit</button>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this evaluation?')">
                                <input type="hidden" name="action" value="delete_evaluation">
                                <input type="hidden" name="evaluation_id" value="<?= $ev['evaluation_id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm" style="font-size:11px;padding:4px 9px;">Del</button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB: PROCESS FLOW -->
<div id="tab-process" style="display:none;">
    <div class="card">
        <div class="card-header"><span class="card-title">Performance Management Process Flow</span></div>
        <div class="card-body">
            <div class="steps-list">
                <?php $steps=[['Employee Completes Onboarding','When onboarding is completed, the employee enters the probation evaluation period.','🎓'],['Create Performance Evaluation Plan','HR defines evaluation criteria and review period (30/60/90-day, 6-month, annual).','📋'],['Manager Performance Evaluation','Supervisor rates each criteria (0–10) with weighted scoring and written feedback.','👔'],['HR Review and Decision','HR decides: Regularization | Extend Probation | Termination.','⚖️'],['Performance History Tracking','All records stored; employees view results in ESS portal.','📈'],['Performance Dashboard','Monitor probation employees, upcoming deadlines, and trends.','📊']];
                foreach ($steps as $i=>[$title,$desc,$icon]): ?>
                <div class="step-item"><div class="step-num done"><?= $i+1 ?></div><div class="step-content"><div class="step-title"><?= $icon ?> <?= $title ?></div><div class="step-desc"><?= $desc ?></div></div></div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><span class="card-title">Database Structure</span></div>
        <div class="card-body">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;">
                <?php $tables=[['performance_evaluations',['evaluation_id (PK)','employee_id (FK)','evaluation_period','overall_score','evaluation_status','decision','probation_start/end']],['evaluation_criteria',['criteria_id (PK)','criteria_name','weight','is_active']],['manager_feedback',['feedback_id (PK)','evaluation_id (FK)','criteria_id (FK)','rating','comments']],['performance_decisions',['decision_id (PK)','evaluation_id (FK)','decision','decision_date','effective_date']]];
                foreach ($tables as [$tname,$cols]): ?>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px;">
                    <div style="font-weight:700;font-size:12px;color:#1e40af;margin-bottom:8px;font-family:monospace;">📦 <?= $tname ?></div>
                    <?php foreach ($cols as $c): ?><div style="font-size:11.5px;color:#475569;padding:2px 0;font-family:monospace;">— <?= $c ?></div><?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- TAB: CRITERIA -->
<div id="tab-criteria" style="display:none;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
        <div><h3 style="font-size:16px;font-weight:600;color:#1e293b;">Evaluation Criteria</h3><p style="font-size:12px;color:#6b7280;">Define weighted scoring criteria.</p></div>
        <button class="btn btn-primary btn-sm" onclick="openModal('addCriteriaModal')">+ Add Criteria</button>
    </div>
    <div class="card"><div class="table-wrapper"><table class="crit-table">
        <thead><tr><th>Criteria Name</th><th>Description</th><th>Max Score</th><th>Weight</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
            <?php foreach ($criteria as $c): ?>
            <tr>
                <td><span class="fw-600"><?= htmlspecialchars($c['criteria_name']) ?></span></td>
                <td style="font-size:12px;color:#6b7280;max-width:260px;"><?= htmlspecialchars($c['criteria_description']??'') ?></td>
                <td style="text-align:center;"><?= $c['max_score'] ?></td>
                <td style="text-align:center;"><span class="badge badge-blue"><?= $c['weight'] ?>×</span></td>
                <td><span class="badge <?= $c['is_active']?'badge-green':'badge-gray' ?>"><?= $c['is_active']?'Active':'Inactive' ?></span></td>
                <td><button class="btn btn-outline btn-sm" style="font-size:11px;" onclick="openEditCriteria(<?= htmlspecialchars(json_encode($c)) ?>)">Edit</button></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div></div>
</div>

<!-- ADD EVALUATION MODAL -->
<div class="modal" id="addEvalModal">
    <div class="modal-header"><span class="modal-title">Create Performance Evaluation</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST"><input type="hidden" name="action" value="add_evaluation">
    <div class="modal-body"><div class="form-grid">
        <div class="form-group full"><label>Employee *</label><select name="employee_id" required><option value="">— Select Employee —</option><?php foreach ($employees as $e): ?><option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['employee_no'].' - '.$e['first_name'].' '.$e['last_name'].' ('.$e['position'].')') ?></option><?php endforeach; ?></select></div>
        <div class="form-group"><label>Evaluation Period *</label><select name="evaluation_period" required><option value="30_day">30-Day Review</option><option value="60_day">60-Day Review</option><option value="90_day" selected>90-Day Probation Review</option><option value="6_month">6-Month Review</option><option value="annual">Annual Review</option></select></div>
        <div class="form-group"><label>Probation Months</label><select name="probation_months"><option value="1">1 Month</option><option value="3" selected>3 Months</option><option value="6">6 Months</option></select></div>
        <div class="form-group"><label>Probation Start *</label><input type="date" name="probation_start" required value="<?= date('Y-m-d') ?>"></div>
        <div class="form-group"><label>Probation End *</label><input type="date" name="probation_end" required id="addProbEnd"></div>
        <div class="form-group"><label>Evaluation Date</label><input type="date" name="evaluation_date" value="<?= date('Y-m-d') ?>"></div>
        <div class="form-group"><label>Status</label><select name="evaluation_status"><option value="pending">Pending</option><option value="in_progress">In Progress</option><option value="completed">Completed</option></select></div>
        <div class="form-group"><label>Initial Decision</label><select name="decision"><option value="pending" selected>Pending</option><option value="regularization">Regularization</option><option value="extend_probation">Extend Probation</option><option value="termination">Termination</option></select></div>
        <div class="form-group full"><label>HR Notes</label><textarea name="hr_notes" rows="2" placeholder="Initial notes..."></textarea></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Create Evaluation</button></div>
    </form>
</div>

<!-- EDIT EVALUATION MODAL -->
<div class="modal" id="editEvalModal">
    <div class="modal-header"><span class="modal-title">Edit Evaluation</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST"><input type="hidden" name="action" value="edit_evaluation"><input type="hidden" name="evaluation_id" id="edit_eval_id">
    <div class="modal-body"><div class="form-grid">
        <div class="form-group"><label>Evaluation Period</label><select name="evaluation_period" id="edit_period"><option value="30_day">30-Day</option><option value="60_day">60-Day</option><option value="90_day">90-Day</option><option value="6_month">6-Month</option><option value="annual">Annual</option></select></div>
        <div class="form-group"><label>Probation Months</label><select name="probation_months" id="edit_pmon"><option value="1">1 Month</option><option value="3">3 Months</option><option value="6">6 Months</option></select></div>
        <div class="form-group"><label>Probation Start</label><input type="date" name="probation_start" id="edit_pstart"></div>
        <div class="form-group"><label>Probation End</label><input type="date" name="probation_end" id="edit_pend"></div>
        <div class="form-group"><label>Evaluation Date</label><input type="date" name="evaluation_date" id="edit_edate"></div>
        <div class="form-group"><label>Status</label><select name="evaluation_status" id="edit_status"><option value="pending">Pending</option><option value="in_progress">In Progress</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></div>
        <div class="form-group"><label>Decision</label><select name="decision" id="edit_decision"><option value="pending">Pending</option><option value="regularization">Regularization</option><option value="extend_probation">Extend Probation</option><option value="termination">Termination</option></select></div>
        <div class="form-group"><label>Decision Date</label><input type="date" name="decision_date" id="edit_ddate"></div>
        <div class="form-group full"><label>HR Notes</label><textarea name="hr_notes" id="edit_notes" rows="2"></textarea></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Update</button></div>
    </form>
</div>

<!-- EVALUATE MODAL -->
<div class="modal" id="evaluateModal" style="max-width:700px;">
    <div class="modal-header"><span class="modal-title" id="evalModalTitle">Evaluate Employee</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST"><input type="hidden" name="action" value="save_feedback"><input type="hidden" name="evaluation_id" id="eval_fid">
    <div class="modal-body">
        <div id="evalEmployeeBar" style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:12px 16px;margin-bottom:18px;font-size:13px;"></div>
        <h4 style="font-size:13px;font-weight:700;color:#374151;margin-bottom:8px;">Performance Criteria Ratings</h4>
        <div id="criteriaRows">
            <?php foreach ($active_criteria as $c): ?>
            <div class="criteria-eval-row">
                <div class="crit-info">
                    <input type="hidden" name="criteria_id[]" value="<?= $c['criteria_id'] ?>">
                    <div class="crit-name"><?= htmlspecialchars($c['criteria_name']) ?></div>
                    <div class="crit-desc"><?= htmlspecialchars($c['criteria_description']??'') ?> <span style="color:#3b82f6;">(weight: <?= $c['weight'] ?>×)</span></div>
                    <input type="text" name="criteria_comments[]" placeholder="Comment (optional)…" style="margin-top:6px;padding:5px 8px;border:1px solid #e2e8f0;border-radius:5px;font-size:11.5px;width:100%;box-sizing:border-box;">
                </div>
                <div class="crit-score-input">
                    <label style="font-size:11px;color:#6b7280;font-weight:600;">Score (0–10)</label>
                    <input type="number" name="rating[]" min="0" max="10" step="0.1" required placeholder="0.0" style="width:100%;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:14px;font-weight:600;text-align:center;" oninput="updateLiveBar(this);calcWeightedScore()">
                    <div class="score-live-bar"><div class="score-live-fill" style="width:0%;background:#e2e8f0;"></div></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px;margin-top:14px;display:flex;align-items:center;justify-content:space-between;">
            <div><div style="font-size:11px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.5px;">Weighted Overall Score</div><div id="overallPreview" style="font-size:28px;font-weight:800;color:#1e293b;">—</div></div>
            <div id="overallBar" style="flex:1;margin:0 20px;height:10px;background:#e2e8f0;border-radius:8px;overflow:hidden;"><div id="overallBarFill" style="height:100%;width:0%;border-radius:8px;background:#3b82f6;transition:width .3s,background .3s;"></div></div>
            <div id="overallLabel" style="font-size:12px;font-weight:600;color:#6b7280;min-width:70px;text-align:right;"></div>
        </div>
        <hr style="margin:16px 0;border:none;border-top:1px solid #e2e8f0;">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
            <div class="form-group" style="grid-column:1/-1;"><label>Overall Comments / Feedback</label><textarea name="overall_comments" id="eval_comments" rows="3" placeholder="Detailed feedback…"></textarea></div>
            <div class="form-group" style="grid-column:1/-1;"><label>Improvement Suggestions</label><textarea name="improvement_suggestions" id="eval_improve" rows="2" placeholder="Areas for improvement…"></textarea></div>
            <div class="form-group"><label>Evaluation Status</label><select name="evaluation_status" id="eval_status"><option value="in_progress">In Progress</option><option value="completed">Completed</option></select></div>
            <div class="form-group"><label>HR Decision</label><select name="decision" id="eval_decision" onchange="toggleDecisionDate(this)"><option value="pending">Pending</option><option value="regularization">✅ Regularization</option><option value="extend_probation">🔄 Extend Probation</option><option value="termination">❌ Termination</option></select></div>
            <div class="form-group" id="decisionDateWrap" style="display:none;"><label>Decision Date</label><input type="date" name="decision_date" id="eval_ddate" value="<?= date('Y-m-d') ?>"></div>
            <div class="form-group" id="effectiveDateWrap" style="display:none;"><label>Effective Date</label><input type="date" name="effective_date" id="eval_effdate"></div>
        </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Save Evaluation</button></div>
    </form>
</div>

<!-- ADD CRITERIA MODAL -->
<div class="modal" id="addCriteriaModal">
    <div class="modal-header"><span class="modal-title" id="criteriaModalTitle">Add Evaluation Criteria</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST"><input type="hidden" name="action" value="save_criteria"><input type="hidden" name="criteria_id" id="crit_id" value="0">
    <div class="modal-body"><div class="form-grid">
        <div class="form-group full"><label>Criteria Name *</label><input type="text" name="criteria_name" id="crit_name" required placeholder="e.g. Job Performance"></div>
        <div class="form-group full"><label>Description</label><textarea name="criteria_description" id="crit_desc" rows="2" placeholder="What this criteria measures…"></textarea></div>
        <div class="form-group"><label>Weight (multiplier)</label><input type="number" name="weight" id="crit_weight" value="1.0" min="0.1" max="5" step="0.1"><span class="form-hint">Higher weight = more impact</span></div>
        <div class="form-group"><label><input type="checkbox" name="is_active" id="crit_active" checked> Active (shown in evaluations)</label></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Save Criteria</button></div>
    </form>
</div>

<script>
function switchTab(name,btn){document.querySelectorAll('[id^="tab-"]').forEach(t=>t.style.display='none');document.querySelectorAll('.perf-tab').forEach(b=>b.classList.remove('active'));document.getElementById('tab-'+name).style.display='block';btn.classList.add('active');}
const periodLabels={'30_day':'30-Day','60_day':'60-Day','90_day':'90-Day','6_month':'6-Month','annual':'Annual'};
function openEvaluateModal(evalId,ev){
    document.getElementById('eval_fid').value=evalId;
    document.getElementById('evalModalTitle').textContent='Evaluate: '+ev.first_name+' '+ev.last_name;
    document.getElementById('evalEmployeeBar').innerHTML='<strong>'+ev.first_name+' '+ev.last_name+'</strong> | '+(ev.employee_no||'')+' | '+(ev.position||'')+' | Period: <strong>'+periodLabels[ev.evaluation_period]+'</strong> | Probation ends: <strong>'+(ev.probation_end||'—')+'</strong>';
    document.getElementById('eval_comments').value=ev.hr_notes||'';
    document.getElementById('eval_status').value=ev.evaluation_status||'in_progress';
    document.getElementById('eval_decision').value=ev.decision||'pending';
    document.getElementById('eval_ddate').value=ev.decision_date||'';
    toggleDecisionDate(document.getElementById('eval_decision'));
    document.querySelectorAll('#criteriaRows input[name="rating[]"]').forEach(inp=>{inp.value='';updateLiveBar(inp);});
    document.getElementById('overallPreview').textContent='—';
    document.getElementById('overallBarFill').style.width='0%';
    document.getElementById('overallLabel').textContent='';
    openModal('evaluateModal');
}
function updateLiveBar(input){const val=Math.min(10,Math.max(0,parseFloat(input.value)||0));const fill=input.closest('.criteria-eval-row')?.querySelector('.score-live-fill');if(!fill)return;fill.style.width=(val/10*100)+'%';fill.style.background=val>=8?'#10b981':val>=6?'#f59e0b':'#ef4444';}
const criteriaWeights=<?= json_encode(array_column(array_filter($criteria,fn($c)=>$c['is_active']),'weight','criteria_id')) ?>;
function calcWeightedScore(){const inputs=document.querySelectorAll('#criteriaRows input[name="rating[]"]');const cids=document.querySelectorAll('#criteriaRows input[name="criteria_id[]"]');let tw=0,ts=0,any=false;inputs.forEach((inp,i)=>{const v=parseFloat(inp.value);if(!isNaN(v)){const w=parseFloat(criteriaWeights[cids[i]?.value]||1);ts+=v*w;tw+=w;any=true;}});const el=document.getElementById('overallPreview');const fill=document.getElementById('overallBarFill');const lbl=document.getElementById('overallLabel');if(!any||tw===0){el.textContent='—';fill.style.width='0%';lbl.textContent='';return;}const o=(ts/tw).toFixed(2);el.textContent=o+' / 10';el.style.color=o>=8?'var(--success)':o>=6?'var(--warning)':'var(--danger)';fill.style.width=(o/10*100)+'%';fill.style.background=o>=8?'#10b981':o>=6?'#f59e0b':'#ef4444';lbl.textContent=o>=8?'🟢 Excellent':o>=6?'🟡 Good':'🔴 Needs Work';}
function toggleDecisionDate(sel){const show=sel.value!=='pending';document.getElementById('decisionDateWrap').style.display=show?'':'none';document.getElementById('effectiveDateWrap').style.display=show?'':'none';}
function openEditModal(ev){document.getElementById('edit_eval_id').value=ev.evaluation_id;document.getElementById('edit_period').value=ev.evaluation_period||'90_day';document.getElementById('edit_pmon').value=ev.probation_months||3;document.getElementById('edit_pstart').value=ev.probation_start||'';document.getElementById('edit_pend').value=ev.probation_end||'';document.getElementById('edit_edate').value=ev.evaluation_date||'';document.getElementById('edit_status').value=ev.evaluation_status||'pending';document.getElementById('edit_decision').value=ev.decision||'pending';document.getElementById('edit_ddate').value=ev.decision_date||'';document.getElementById('edit_notes').value=ev.hr_notes||'';openModal('editEvalModal');}
function openEditCriteria(c){document.getElementById('criteriaModalTitle').textContent='Edit Criteria';document.getElementById('crit_id').value=c.criteria_id;document.getElementById('crit_name').value=c.criteria_name;document.getElementById('crit_desc').value=c.criteria_description||'';document.getElementById('crit_weight').value=c.weight;document.getElementById('crit_active').checked=c.is_active==1;openModal('addCriteriaModal');}
document.querySelector('[name="probation_start"]')?.addEventListener('change',function(){const mon=parseInt(document.querySelector('[name="probation_months"]')?.value||3);const s=new Date(this.value);s.setMonth(s.getMonth()+mon);const e=document.getElementById('addProbEnd');if(e)e.value=s.toISOString().split('T')[0];});
</script>
<?php require_once '../includes/footer.php'; ?>