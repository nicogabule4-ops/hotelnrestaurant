<?php
require_once '../includes/db.php';
$page_title = 'New Hire Onboarding';
$base_path = '../';
$db = getDB();

$msg = '';

// ── ENSURE onboarding_tasks & employee_documents TABLES EXIST ──────────────
$db->query("CREATE TABLE IF NOT EXISTS onboarding_tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    task_key VARCHAR(80) NOT NULL,
    task_label VARCHAR(255) NOT NULL,
    task_description TEXT,
    is_completed TINYINT(1) DEFAULT 0,
    completed_at DATETIME DEFAULT NULL,
    completed_by VARCHAR(100) DEFAULT NULL,
    due_date DATE DEFAULT NULL,
    sort_order INT DEFAULT 0,
    created_at DATETIME DEFAULT NOW()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$db->query("CREATE TABLE IF NOT EXISTS employee_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    onboarding_id INT DEFAULT NULL,
    document_type VARCHAR(100) NOT NULL,
    document_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) DEFAULT NULL,
    status ENUM('pending','submitted','verified','rejected') DEFAULT 'pending',
    notes TEXT,
    submitted_at DATETIME DEFAULT NULL,
    verified_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT NOW()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// Add onboarding_id column if table existed without it
$db->query("ALTER TABLE employee_documents ADD COLUMN IF NOT EXISTS onboarding_id INT DEFAULT NULL");

// ── ENSURE qr_token column exists on employee_accounts ──────────────────────
$db->query("ALTER TABLE employee_accounts ADD COLUMN IF NOT EXISTS qr_token VARCHAR(64) DEFAULT NULL UNIQUE");

// ── ENSURE employee_status column exists on employees ───────────────────────
$db->query("ALTER TABLE employees ADD COLUMN IF NOT EXISTS employee_status ENUM('onboarding','active','inactive','resigned','terminated') DEFAULT 'onboarding'");

// ── HELPER: Assign a unique QR token to an employee account ─────────────────
function assignQrToken($db, $employee_id) {
    $eid = (int)$employee_id;
    // Only assign if account exists and qr_token is not yet set
    $row = $db->query("SELECT id, qr_token FROM employee_accounts WHERE employee_id=$eid LIMIT 1")->fetch_assoc();
    if ($row && empty($row['qr_token'])) {
        do {
            $token = bin2hex(random_bytes(16)); // 32-char hex token
        } while ($db->query("SELECT id FROM employee_accounts WHERE qr_token='$token'")->num_rows > 0);
        $db->query("UPDATE employee_accounts SET qr_token='$token' WHERE employee_id=$eid");
    }
}

// ── HELPER: Generate default onboarding tasks for a new employee ────────────
function generateOnboardingTasks($db, $employee_id) {
    $existing = $db->query("SELECT id FROM onboarding_tasks WHERE employee_id=$employee_id LIMIT 1");
    if ($existing && $existing->num_rows > 0) return; // already generated
    $eid = (int)$employee_id;
    $tasks = [
        ['account_activation',   'Account Activation',       'Employee activates ESS portal account and changes temporary password.',  1],
        ['orientation',          'Orientation',              'HR orientation session completed.',                                       2],
        ['policy_agreement',     'Policy Agreement',         'Employee reads and signs company policies and code of conduct.',          3],
        ['profile_completion',   'Profile Completion',       'Employee completes their profile in the ESS portal.',                    4],
        ['document_submission',  'Document Submission',      'Employee submits all required government and company documents.',         5],
        ['dept_introduction',    'Department Introduction',  'Employee is introduced to department head and team members.',            6],
        ['training_completion',  'Training Completion',      'Required training modules completed.',                                   7],
    ];
    foreach ($tasks as [$key, $label, $desc, $order]) {
        $key   = $db->real_escape_string($key);
        $label = $db->real_escape_string($label);
        $desc  = $db->real_escape_string($desc);
        $db->query("INSERT INTO onboarding_tasks (employee_id, task_key, task_label, task_description, sort_order) VALUES ($eid, '$key', '$label', '$desc', $order)");
    }
}

// ── HELPER: Generate default document requirements ─────────────────────────
function generateDocumentRequirements($db, $employee_id, $onboarding_id) {
    $existing = $db->query("SELECT id FROM employee_documents WHERE employee_id=$employee_id LIMIT 1");
    if ($existing && $existing->num_rows > 0) return;
    $docs = [
        'Government-Issued ID',
        'SSS Number / E1 Form',
        'PhilHealth Number',
        'Pag-IBIG Number',
        'TIN / BIR Form 1902',
        'NBI Clearance',
        'Signed Employment Contract',
        'Bank Account Details',
    ];
    $eid = (int)$employee_id;
    $oid = (int)$onboarding_id;
    foreach ($docs as $doc) {
        $doc_esc = $db->real_escape_string($doc);
        $db->query("INSERT INTO employee_documents (employee_id, onboarding_id, document_type, document_name) VALUES ($eid, $oid, '$doc_esc', '$doc_esc')");
    }
}

// Add Employee + Create Onboarding Record
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_employee') {
        $eno = generateNo('EMP', 'employees', 'employee_no');
        $stmt = $db->prepare("INSERT INTO employees (employee_no,first_name,last_name,email,phone,address,position,department_id,employment_type,date_hired,salary) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param('ssssssssssd',
            $eno, $_POST['first_name'], $_POST['last_name'], $_POST['email'],
            $_POST['phone'], $_POST['address'], $_POST['position'],
            $_POST['department_id'], $_POST['employment_type'],
            $_POST['date_hired'], $_POST['salary']
        );
        $stmt->execute();
        $eid = $db->insert_id;

        // Create onboarding record
        $db->query("INSERT INTO onboarding_records (employee_id, offer_sent_date) VALUES ($eid, '".date('Y-m-d')."')");
        $ob_id = $db->insert_id;

        // Update applicant if linked
        if (!empty($_POST['applicant_id'])) {
            $aid = (int)$_POST['applicant_id'];
            $db->query("UPDATE applicants SET status='hired' WHERE id=$aid");
            $db->query("UPDATE employees SET applicant_id=$aid WHERE id=$eid");
        }

        // ── AUTO-GENERATE EMPLOYEE PORTAL CREDENTIALS ──────────────────────
        $fn   = strtolower(preg_replace('/\s+/', '', $_POST['first_name']));
        $ln   = strtolower(preg_replace('/\s+/', '', $_POST['last_name']));
        $base_username = $fn . '.' . $ln;
        $username = $base_username;
        $counter  = 1;
        while ($db->query("SELECT id FROM employee_accounts WHERE username='$username'")->num_rows > 0) {
            $username = $base_username . $counter++;
        }
        $temp_pass   = 'Welcome@' . date('Y');
        $hashed_pass = password_hash($temp_pass, PASSWORD_DEFAULT);
        $db->query("INSERT INTO employee_accounts (employee_id, username, password, temp_password, must_change_password, is_active) VALUES ($eid, '$username', '$hashed_pass', '$temp_pass', 1, 1)");
        $db->query("UPDATE onboarding_records SET system_account_created=1 WHERE employee_id=$eid");
        assignQrToken($db, $eid);

        // ── AUTO-GENERATE ONBOARDING TASKS & DOCUMENT REQUIREMENTS ─────────
        generateOnboardingTasks($db, $eid);
        generateDocumentRequirements($db, $eid, $ob_id);

        $msg = 'success:Employee added! Portal credentials — Username: ' . $username . ' | Temp Password: ' . $temp_pass;
    }

    // ── AUTO-CONVERT HIRED APPLICANT ────────────────────────────────────────
    // Triggered when applicant status changes to 'hired' from Recruitment module
    if ($action === 'convert_hired_applicant') {
        $aid = (int)$_POST['applicant_id'];
        $app = $db->query("SELECT * FROM applicants WHERE id=$aid AND status='hired' LIMIT 1")->fetch_assoc();
        if ($app) {
            // Check if already converted
            $already = $db->query("SELECT id FROM employees WHERE applicant_id=$aid LIMIT 1")->fetch_assoc();
            if (!$already) {
                $eno = generateNo('EMP', 'employees', 'employee_no');
                $dept_id = $app['department_id'] ?? 'NULL';
                $pos = $db->real_escape_string($app['position_applied'] ?? '');
                $fname = $db->real_escape_string($app['first_name']);
                $lname = $db->real_escape_string($app['last_name']);
                $email = $db->real_escape_string($app['email'] ?? '');
                $phone = $db->real_escape_string($app['phone'] ?? '');
                $db->query("INSERT INTO employees (employee_no, first_name, last_name, email, phone, position, department_id, employment_type, date_hired, applicant_id)
                            VALUES ('$eno','$fname','$lname','$email','$phone','$pos'," . ($dept_id ?: 'NULL') . ",'probationary','".date('Y-m-d')."',$aid)");
                $eid = $db->insert_id;
                $db->query("INSERT INTO onboarding_records (employee_id, offer_sent_date) VALUES ($eid, '".date('Y-m-d')."')");
                $ob_id = $db->insert_id;

                $fn = strtolower(preg_replace('/\s+/', '', $app['first_name']));
                $ln = strtolower(preg_replace('/\s+/', '', $app['last_name']));
                $base = $fn . '.' . $ln;
                $uname = $base; $c = 1;
                while ($db->query("SELECT id FROM employee_accounts WHERE username='$uname'")->num_rows > 0) {
                    $uname = $base . $c++;
                }
                $tpass = 'Welcome@' . date('Y');
                $hashed = password_hash($tpass, PASSWORD_DEFAULT);
                $db->query("INSERT INTO employee_accounts (employee_id, username, password, temp_password, must_change_password, is_active) VALUES ($eid, '$uname', '$hashed', '$tpass', 1, 1)");
                $db->query("UPDATE onboarding_records SET system_account_created=1 WHERE employee_id=$eid");
                assignQrToken($db, $eid);
                generateOnboardingTasks($db, $eid);
                generateDocumentRequirements($db, $eid, $ob_id);
                $msg = 'success:Applicant converted to employee! Username: ' . $uname . ' | Temp Password: ' . $tpass;
            } else {
                $msg = 'info:This applicant has already been converted to an employee.';
            }
        } else {
            $msg = 'error:Applicant not found or not marked as hired.';
        }
    }

    if ($action === 'update_onboarding') {
        $oid = (int)$_POST['onboarding_id'];
        $fields = ['offer_sent_date','offer_accepted_date','document_list','notes'];
        $checks = ['employee_record_created','documents_submitted','system_account_created','id_card_issued','department_assigned','orientation_completed','training_scheduled'];
        $sets = [];
        foreach ($fields as $f) { $v = $db->real_escape_string($_POST[$f] ?? ''); $sets[] = "$f='$v'"; }
        foreach ($checks as $c) { $v = isset($_POST[$c]) ? 1 : 0; $sets[] = "$c=$v"; }
        $allDone = true;
        foreach ($checks as $c) { if (!isset($_POST[$c])) { $allDone = false; break; } }
        $status = $allDone ? 'completed' : 'in_progress';
        $completed = $allDone ? ", completed_at=NOW()" : '';
        $setStr = implode(',', $sets);
        $db->query("UPDATE onboarding_records SET $setStr, onboarding_status='$status'$completed WHERE id=$oid");

        // ── ASSIGN QR TOKEN when system_account_created is ticked ───────────
        if (isset($_POST['system_account_created'])) {
            $emp_qr = $db->query("SELECT employee_id FROM onboarding_records WHERE id=$oid LIMIT 1")->fetch_assoc();
            if ($emp_qr) assignQrToken($db, $emp_qr['employee_id']);
        }

        // ── ACTIVATE EMPLOYEE when onboarding completed ─────────────────────
        if ($allDone) {
            $emp_id_for_ob = $db->query("SELECT employee_id FROM onboarding_records WHERE id=$oid LIMIT 1")->fetch_assoc();
            if ($emp_id_for_ob) {
                $eid_act = (int)$emp_id_for_ob['employee_id'];
                // Update employee status to active (add column if needed)
                $db->query("ALTER TABLE employees ADD COLUMN IF NOT EXISTS employee_status ENUM('onboarding','active','inactive','resigned','terminated') DEFAULT 'onboarding'");
                $db->query("UPDATE employees SET employee_status='active' WHERE id=$eid_act");
                $db->query("UPDATE employee_accounts SET is_active=1 WHERE employee_id=$eid_act");
            }
        }
        $msg = 'success:Onboarding updated!';
    }

    // ── ONBOARDING TASK TOGGLE ──────────────────────────────────────────────
    if ($action === 'toggle_task') {
        $tid = (int)$_POST['task_id'];
        $done = (int)$_POST['is_completed'];
        $completed_at = $done ? ", completed_at=NOW(), completed_by='HR'" : ", completed_at=NULL, completed_by=NULL";
        $db->query("UPDATE onboarding_tasks SET is_completed=$done$completed_at WHERE id=$tid");
        if (isset($_POST['ajax']) && $_POST['ajax'] === '1') {
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
            exit;
        }
        $msg = 'success:Task updated.';
    }

    // ── DOCUMENT STATUS UPDATE ──────────────────────────────────────────────
    if ($action === 'update_document') {
        $did    = (int)$_POST['doc_id'];
        $status = $db->real_escape_string($_POST['doc_status'] ?? 'pending');
        $notes  = $db->real_escape_string($_POST['doc_notes'] ?? '');
        $submitted = ($status === 'submitted' || $status === 'verified') ? ", submitted_at=IFNULL(submitted_at,NOW())" : '';
        $verified  = $status === 'verified' ? ", verified_at=NOW()" : '';
        $db->query("UPDATE employee_documents SET status='$status', notes='$notes'$submitted$verified WHERE id=$did");

        // Sync documents_submitted flag on onboarding_records
        $doc_info = $db->query("SELECT employee_id FROM employee_documents WHERE id=$did LIMIT 1")->fetch_assoc();
        if ($doc_info) {
            $eid_d = (int)$doc_info['employee_id'];
            $pending = $db->query("SELECT id FROM employee_documents WHERE employee_id=$eid_d AND status='pending'")->num_rows;
            if ($pending === 0) {
                $db->query("UPDATE onboarding_records SET documents_submitted=1 WHERE employee_id=$eid_d");
            }
        }
        $msg = 'success:Document status updated.';
    }

    // ── ADD CUSTOM DOCUMENT ─────────────────────────────────────────────────
    if ($action === 'add_document') {
        $eid_d    = (int)$_POST['emp_id'];
        $ob_id_d  = (int)$_POST['ob_id'];
        $doc_type = $db->real_escape_string($_POST['doc_type'] ?? '');
        $doc_name = $db->real_escape_string($_POST['doc_name'] ?? '');
        if ($doc_type) {
            $db->query("INSERT INTO employee_documents (employee_id, onboarding_id, document_type, document_name) VALUES ($eid_d, $ob_id_d, '$doc_type', '$doc_name')");
            $msg = 'success:Document requirement added.';
        }
    }

    // ── GENERATE / RESET CREDENTIALS ───────────────────────────────────────
    if ($action === 'generate_credentials') {
        $eid = (int)$_POST['emp_id'];
        $fn  = strtolower(preg_replace('/\s+/', '', $_POST['first_name'] ?? ''));
        $ln  = strtolower(preg_replace('/\s+/', '', $_POST['last_name']  ?? ''));
        $base = $fn . '.' . $ln;
        $uname = $base; $c = 1;
        while ($db->query("SELECT id FROM employee_accounts WHERE username='$uname' AND employee_id != $eid")->num_rows > 0) {
            $uname = $base . $c++;
        }
        $tpass  = 'Welcome@' . date('Y');
        $hashed = password_hash($tpass, PASSWORD_DEFAULT);
        $existing = $db->query("SELECT id FROM employee_accounts WHERE employee_id=$eid LIMIT 1")->fetch_assoc();
        if ($existing) {
            $db->query("UPDATE employee_accounts SET username='$uname', password='$hashed', temp_password='$tpass', must_change_password=1, is_active=1 WHERE employee_id=$eid");
        } else {
            $db->query("INSERT INTO employee_accounts (employee_id, username, password, temp_password, must_change_password, is_active) VALUES ($eid, '$uname', '$hashed', '$tpass', 1, 1)");
        }
        $db->query("UPDATE onboarding_records SET system_account_created=1 WHERE employee_id=$eid");
        assignQrToken($db, $eid);
        $msg = 'success:Credentials created! Username: ' . $uname . ' | Temp Password: ' . $tpass;
    }

    if ($action === 'reset_password') {
        $eid   = (int)$_POST['emp_id'];
        $tpass = 'Welcome@' . date('Y');
        $hashed = password_hash($tpass, PASSWORD_DEFAULT);
        $db->query("UPDATE employee_accounts SET password='$hashed', temp_password='$tpass', must_change_password=1 WHERE employee_id=$eid");
        $msg = 'success:Password reset! New temp password: ' . $tpass;
        if (isset($_POST['ajax']) && $_POST['ajax'] === '1') {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'temp_password' => $tpass, 'message' => 'Password reset successfully']);
            exit;
        }
    }

    if ($action === 'toggle_account') {
        $eid    = (int)$_POST['emp_id'];
        $status = (int)$_POST['status'];
        $db->query("UPDATE employee_accounts SET is_active=$status WHERE employee_id=$eid");
        $msg = 'success:Account ' . ($status ? 'activated' : 'deactivated') . ' successfully.';
    }

} // end POST block

if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $db->query("DELETE FROM employees WHERE id=$id");
    $msg = 'success:Employee deleted.';
}

$search = $_GET['search'] ?? '';
$where = '1=1';
if ($search) $where .= " AND (e.first_name LIKE '%$search%' OR e.last_name LIKE '%$search%' OR e.employee_no LIKE '%$search%' OR e.position LIKE '%$search%')";

$employees = $db->query("SELECT e.*, d.dept_name, o.id as ob_id, o.offer_sent_date, o.offer_accepted_date, o.employee_record_created, o.documents_submitted, o.system_account_created, o.id_card_issued, o.department_assigned, o.orientation_completed, o.training_scheduled, o.onboarding_status, o.document_list, o.notes as ob_notes FROM employees e LEFT JOIN departments d ON e.department_id=d.id LEFT JOIN onboarding_records o ON o.employee_id=e.id WHERE $where ORDER BY e.date_hired DESC");
$erows = [];
while ($r = $employees->fetch_assoc()) $erows[] = $r;

$depts = [];
$dr = $db->query("SELECT * FROM departments ORDER BY dept_name");
while ($d = $dr->fetch_assoc()) $depts[] = $d;

$applicants_forhire = $db->query("SELECT id, CONCAT(applicant_no,' - ',first_name,' ',last_name,' (',position_applied,')') as label FROM applicants WHERE status='for_hiring' ORDER BY first_name");
$afoptions = [];
while ($a = $applicants_forhire->fetch_assoc()) $afoptions[] = $a;

// ── HIRED APPLICANTS NOT YET CONVERTED ──────────────────────────────────────
$hired_pending = $db->query("SELECT a.id, a.applicant_no, a.first_name, a.last_name, a.position_applied FROM applicants a LEFT JOIN employees e ON e.applicant_id=a.id WHERE a.status='hired' AND e.id IS NULL ORDER BY a.first_name");
$hired_pending_rows = [];
while ($hp = $hired_pending->fetch_assoc()) $hired_pending_rows[] = $hp;

function obProgress($row) {
    $checks = ['employee_record_created','documents_submitted','system_account_created','id_card_issued','department_assigned','orientation_completed','training_scheduled'];
    $done = 0;
    foreach ($checks as $c) if ($row[$c]) $done++;
    return ['done'=>$done,'total'=>count($checks),'pct'=>round($done/count($checks)*100)];
}

require_once '../includes/header.php';
if ($msg) { [$t,$txt] = explode(':',$msg,2); echo "<script>document.addEventListener('DOMContentLoaded',()=>showToast('".addslashes($txt)."','$t'));</script>"; }
?>

<!-- ── HIRED APPLICANTS PENDING CONVERSION BANNER ──────────────────────── -->
<?php if (!empty($hired_pending_rows)): ?>
<div class="card" style="margin-bottom:20px;border-left:4px solid #f59e0b;">
    <div class="card-header" style="background:#fffbeb;">
        <span class="card-title" style="color:#92400e;">⚠️ Hired Applicants Pending Employee Conversion (<?= count($hired_pending_rows) ?>)</span>
    </div>
    <div class="card-body" style="padding-top:12px;">
        <p style="font-size:13px;color:#64748b;margin-bottom:14px;">The following applicants have been marked as <strong>Hired</strong> in Recruitment but have not yet been converted to employees. Click <em>Convert</em> to automatically create their employee record, onboarding checklist, and ESS account.</p>
        <div style="display:flex;flex-direction:column;gap:8px;">
        <?php foreach ($hired_pending_rows as $hp): ?>
        <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#fff;border:1px solid #fde68a;border-radius:8px;">
            <div>
                <span style="font-weight:600;color:#0f172a;"><?= e($hp['first_name'].' '.$hp['last_name']) ?></span>
                <span class="text-muted" style="font-size:12.5px;margin-left:8px;"><?= e($hp['applicant_no']) ?> &bull; <?= e($hp['position_applied']) ?></span>
            </div>
            <form method="POST" style="margin:0;" onsubmit="return confirm('Convert <?= e($hp['first_name'].' '.$hp['last_name']) ?> to employee? This will create their employee record, ESS account, and onboarding tasks automatically.');">
                <input type="hidden" name="action" value="convert_hired_applicant">
                <input type="hidden" name="applicant_id" value="<?= $hp['id'] ?>">
                <button type="submit" class="btn btn-primary btn-sm">✅ Convert to Employee</button>
            </form>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="filter-bar">
    <div class="search-wrap">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="text" placeholder="Search employee name, ID, position..." class="table-search" data-target="#empTable">
    </div>
    <button class="btn btn-primary" onclick="openModal('addEmpModal')">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
        Add New Employee
    </button>
</div>

<!-- Onboarding Cards -->
<?php foreach ($erows as $emp):
    $prog = obProgress($emp);
    $ob_status_class = $emp['onboarding_status'] === 'completed' ? 'badge-green' : 'badge-blue';

    // Load onboarding tasks for this employee
    $tasks_result = $db->query("SELECT * FROM onboarding_tasks WHERE employee_id={$emp['id']} ORDER BY sort_order ASC");
    $tasks = [];
    while ($t = $tasks_result->fetch_assoc()) $tasks[] = $t;
    // Auto-generate if missing
    if (empty($tasks) && $emp['ob_id']) {
        generateOnboardingTasks($db, $emp['id']);
        $tasks_result = $db->query("SELECT * FROM onboarding_tasks WHERE employee_id={$emp['id']} ORDER BY sort_order ASC");
        while ($t = $tasks_result->fetch_assoc()) $tasks[] = $t;
    }
    $tasks_done  = count(array_filter($tasks, fn($t) => $t['is_completed']));
    $tasks_total = count($tasks);

    // Load employee documents
    $docs_result = $db->query("SELECT * FROM employee_documents WHERE employee_id={$emp['id']} ORDER BY id ASC");
    $edocs = [];
    while ($d = $docs_result->fetch_assoc()) $edocs[] = $d;
    // Auto-generate if missing
    if (empty($edocs) && $emp['ob_id']) {
        generateDocumentRequirements($db, $emp['id'], $emp['ob_id']);
        $docs_result = $db->query("SELECT * FROM employee_documents WHERE employee_id={$emp['id']} ORDER BY id ASC");
        while ($d = $docs_result->fetch_assoc()) $edocs[] = $d;
    }
    $docs_submitted = count(array_filter($edocs, fn($d) => in_array($d['status'], ['submitted','verified'])));
    $docs_total     = count($edocs);
?>
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div>
            <span class="card-title"><?= e($emp['first_name'].' '.$emp['last_name']) ?></span>
            <span class="text-muted" style="font-size:13px;margin-left:10px;"><?= e($emp['employee_no']) ?> &bull; <?= e($emp['position']) ?> &bull; <?= e($emp['dept_name'] ?? '—') ?></span>
        </div>
        <div class="d-flex gap-8">
            <span class="badge <?= $ob_status_class ?>"><?= ucfirst(str_replace('_',' ',$emp['onboarding_status'] ?? 'in_progress')) ?></span>
            <?php
                // Show active badge if employee_status column exists
                $emp_status = $emp['employee_status'] ?? 'onboarding';
                if ($emp_status === 'active'): ?>
                <span class="badge badge-green">✅ Active Employee</span>
            <?php endif; ?>
            <span class="badge badge-gray"><?= date('M d, Y', strtotime($emp['date_hired'])) ?></span>
            <button class="btn btn-outline btn-sm" onclick="openModal('ob_modal_<?= $emp['id'] ?>')">Manage Onboarding</button>
            <button class="btn btn-outline btn-sm" style="background:#f0fdf4;border-color:#bbf7d0;color:#15803d;" onclick="openModal('tasks_modal_<?= $emp['id'] ?>')">📋 Tasks (<?= $tasks_done ?>/<?= $tasks_total ?>)</button>
            <button class="btn btn-outline btn-sm" style="background:#faf5ff;border-color:#e9d5ff;color:#7c3aed;" onclick="openModal('docs_modal_<?= $emp['id'] ?>')">📁 Documents (<?= $docs_submitted ?>/<?= $docs_total ?>)</button>
            <button class="btn btn-outline btn-sm" style="background:#eff6ff;border-color:#bfdbfe;color:#1d4ed8;" onclick="openModal('cred_modal_<?= $emp['id'] ?>')">🔑 Credentials</button>
            <button class="btn btn-danger btn-sm" onclick="confirmDelete('?delete=<?= $emp['id'] ?>')">Delete</button>
        </div>
    </div>
    <div class="card-body" style="padding-top:16px;">
        <!-- Onboarding Progress Bar -->
        <div style="margin-bottom:12px;">
            <div class="score-bar-label">
                <span>Onboarding Progress</span>
                <span><?= $prog['done'] ?>/<?= $prog['total'] ?> Steps — <?= $prog['pct'] ?>%</span>
            </div>
            <div class="score-bar">
                <div class="score-bar-fill <?= $prog['pct'] >= 100 ? 'good' : ($prog['pct'] >= 50 ? 'average' : 'poor') ?>" data-width="<?= $prog['pct'] ?>" style="width:<?= $prog['pct'] ?>%"></div>
            </div>
        </div>
        <!-- Task Progress Bar -->
        <?php if ($tasks_total > 0):
            $task_pct = round($tasks_done / $tasks_total * 100); ?>
        <div style="margin-bottom:16px;">
            <div class="score-bar-label">
                <span>Task Completion</span>
                <span><?= $tasks_done ?>/<?= $tasks_total ?> Tasks — <?= $task_pct ?>%</span>
            </div>
            <div class="score-bar">
                <div class="score-bar-fill <?= $task_pct >= 100 ? 'good' : ($task_pct >= 50 ? 'average' : 'poor') ?>" style="width:<?= $task_pct ?>%"></div>
            </div>
        </div>
        <?php endif; ?>
        <!-- Step Chips -->
        <div style="display:flex;flex-wrap:wrap;gap:8px;">
            <?php
            $stepNames = ['employee_record_created'=>'Employee Record','documents_submitted'=>'Documents Submitted','system_account_created'=>'Account Created','id_card_issued'=>'ID Card Issued','department_assigned'=>'Dept. Assigned','orientation_completed'=>'Orientation Done','training_scheduled'=>'Training Scheduled'];
            foreach ($stepNames as $k=>$label):
                $done = $emp[$k] ?? 0;
            ?>
            <span class="badge <?= $done ? 'badge-green' : 'badge-gray' ?>">
                <?= $done ? '✓' : '○' ?> <?= $label ?>
            </span>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Onboarding Checklist Modal -->
<div class="modal" id="ob_modal_<?= $emp['id'] ?>">
    <div class="modal-header">
        <span class="modal-title">Onboarding — <?= e($emp['first_name'].' '.$emp['last_name']) ?></span>
        <button class="modal-close" onclick="closeModal()">✕</button>
    </div>
    <form method="POST">
    <input type="hidden" name="action" value="update_onboarding">
    <input type="hidden" name="onboarding_id" value="<?= $emp['ob_id'] ?>">
    <div class="modal-body">
        <div class="form-grid" style="margin-bottom:16px;">
            <div class="form-group"><label>Offer Sent Date</label><input type="date" name="offer_sent_date" value="<?= e($emp['offer_sent_date']) ?>"></div>
            <div class="form-group"><label>Offer Accepted Date</label><input type="date" name="offer_accepted_date" value="<?= e($emp['offer_accepted_date']) ?>"></div>
            <div class="form-group full"><label>Documents Submitted</label><input type="text" name="document_list" value="<?= e($emp['document_list']) ?>" placeholder="e.g. ID, Contracts, SSS, PhilHealth, BIR..."></div>
        </div>

        <div class="process-flow">
            <h3>Onboarding Checklist</h3>
            <?php $checks = [
                'employee_record_created' => 'Employee Record Created — System converts applicant to employee.',
                'documents_submitted'     => 'Document Submission — ID, contracts, government requirements.',
                'system_account_created'  => 'Account Creation — System login / ID card.',
                'id_card_issued'          => 'ID Card Issued — Physical ID card given to employee.',
                'department_assigned'     => 'Department Assignment — Assign to kitchen / front desk / housekeeping.',
                'orientation_completed'   => 'Orientation Completed — HR orientation done.',
                'training_scheduled'      => 'Training Scheduled — Training schedule provided.',
            ]; ?>
            <?php foreach ($checks as $k=>$label): ?>
            <div class="check-item">
                <input type="checkbox" name="<?= $k ?>" id="<?= $k ?>_<?= $emp['id'] ?>" <?= ($emp[$k] ?? 0) ? 'checked' : '' ?>>
                <label for="<?= $k ?>_<?= $emp['id'] ?>"><?= $label ?></label>
            </div>
            <?php endforeach; ?>
        </div>

        <?php if ($emp['onboarding_status'] !== 'completed'): ?>
        <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:12px 14px;font-size:12.5px;color:#15803d;margin-top:12px;">
            💡 <strong>Auto-Activate:</strong> When all checklist items are ticked, the employee's status will automatically be set to <strong>Active</strong> and their ESS account will be fully enabled.
        </div>
        <?php endif; ?>

        <div class="form-group" style="margin-top:12px;"><label>Notes</label><textarea name="notes" rows="3"><?= e($emp['ob_notes']) ?></textarea></div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-success">Save Checklist</button>
    </div>
    </form>
</div>

<!-- ── ONBOARDING TASKS MODAL ────────────────────────────────────────────── -->
<div class="modal" id="tasks_modal_<?= $emp['id'] ?>">
    <div class="modal-header">
        <span class="modal-title">📋 Onboarding Tasks — <?= e($emp['first_name'].' '.$emp['last_name']) ?></span>
        <button class="modal-close" onclick="closeModal()">✕</button>
    </div>
    <div class="modal-body">
        <?php if (!empty($tasks)): ?>
        <div style="margin-bottom:16px;padding:10px 14px;background:#f8fafc;border-radius:8px;display:flex;align-items:center;justify-content:space-between;">
            <span style="font-size:13px;color:#64748b;">Task Completion</span>
            <span style="font-size:13px;font-weight:700;color:#0f172a;"><?= $tasks_done ?>/<?= $tasks_total ?> completed</span>
        </div>
        <div style="display:flex;flex-direction:column;gap:8px;">
        <?php foreach ($tasks as $task):
            $task_done_class = $task['is_completed'] ? '#f0fdf4' : '#fff';
            $task_border     = $task['is_completed'] ? '#bbf7d0' : '#e2e8f0';
        ?>
        <div style="background:<?= $task_done_class ?>;border:1px solid <?= $task_border ?>;border-radius:10px;padding:14px 16px;">
            <div style="display:flex;align-items:flex-start;gap:12px;">
                <form method="POST" style="margin:0;flex-shrink:0;margin-top:2px;">
                    <input type="hidden" name="action" value="toggle_task">
                    <input type="hidden" name="task_id" value="<?= $task['id'] ?>">
                    <input type="hidden" name="is_completed" value="<?= $task['is_completed'] ? 0 : 1 ?>">
                    <button type="submit" style="width:22px;height:22px;border-radius:50%;border:2px solid <?= $task['is_completed'] ? '#16a34a' : '#cbd5e1' ?>;background:<?= $task['is_completed'] ? '#16a34a' : 'transparent' ?>;color:#fff;font-size:12px;cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0;line-height:1;" title="<?= $task['is_completed'] ? 'Mark incomplete' : 'Mark complete' ?>">
                        <?= $task['is_completed'] ? '✓' : '' ?>
                    </button>
                </form>
                <div style="flex:1;">
                    <div style="font-size:13.5px;font-weight:<?= $task['is_completed'] ? '600' : '700' ?>;color:<?= $task['is_completed'] ? '#15803d' : '#0f172a' ?>;<?= $task['is_completed'] ? 'text-decoration:line-through;opacity:.7;' : '' ?>"><?= e($task['task_label']) ?></div>
                    <div style="font-size:12px;color:#64748b;margin-top:3px;"><?= e($task['task_description']) ?></div>
                    <?php if ($task['completed_at']): ?>
                    <div style="font-size:11px;color:#16a34a;margin-top:4px;">✅ Completed <?= date('M d, Y g:i A', strtotime($task['completed_at'])) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div style="text-align:center;padding:28px;color:#64748b;">
            <div style="font-size:32px;margin-bottom:8px;">📋</div>
            <div>No tasks generated yet. Tasks are auto-created when an employee is added.</div>
        </div>
        <?php endif; ?>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Close</button>
    </div>
</div>

<!-- ── DOCUMENT SUBMISSION MODAL ─────────────────────────────────────────── -->
<div class="modal" id="docs_modal_<?= $emp['id'] ?>">
    <div class="modal-header">
        <span class="modal-title">📁 Document Submission — <?= e($emp['first_name'].' '.$emp['last_name']) ?></span>
        <button class="modal-close" onclick="closeModal()">✕</button>
    </div>
    <div class="modal-body">
        <!-- Summary row -->
        <div style="display:flex;gap:10px;margin-bottom:16px;">
            <?php
            $doc_counts = ['pending'=>0,'submitted'=>0,'verified'=>0,'rejected'=>0];
            foreach ($edocs as $d) $doc_counts[$d['status']] = ($doc_counts[$d['status']] ?? 0) + 1;
            $badge_map = ['pending'=>['badge-gray','Pending'],'submitted'=>['badge-blue','Submitted'],'verified'=>['badge-green','Verified'],'rejected'=>['badge-red','Rejected']];
            foreach ($doc_counts as $st=>$cnt): if ($cnt < 1) continue; ?>
            <span class="badge <?= $badge_map[$st][0] ?>"><?= $badge_map[$st][1] ?>: <?= $cnt ?></span>
            <?php endforeach; ?>
        </div>

        <!-- Document list -->
        <?php if (!empty($edocs)): ?>
        <div style="display:flex;flex-direction:column;gap:6px;margin-bottom:20px;">
        <?php foreach ($edocs as $doc):
            $st = $doc['status'];
            $bg = ['pending'=>'#fff','submitted'=>'#eff6ff','verified'=>'#f0fdf4','rejected'=>'#fef2f2'][$st];
            $br = ['pending'=>'#e2e8f0','submitted'=>'#bfdbfe','verified'=>'#bbf7d0','rejected'=>'#fecaca'][$st];
            $st_label = ucfirst($st);
        ?>
        <div style="background:<?= $bg ?>;border:1px solid <?= $br ?>;border-radius:8px;padding:12px 14px;">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <div style="flex:1;min-width:150px;">
                    <div style="font-size:13px;font-weight:600;color:#0f172a;"><?= e($doc['document_name']) ?></div>
                    <?php if ($doc['notes']): ?><div style="font-size:11.5px;color:#64748b;margin-top:2px;"><?= e($doc['notes']) ?></div><?php endif; ?>
                </div>
                <form method="POST" style="margin:0;display:flex;align-items:center;gap:8px;">
                    <input type="hidden" name="action" value="update_document">
                    <input type="hidden" name="doc_id" value="<?= $doc['id'] ?>">
                    <input type="text" name="doc_notes" placeholder="Notes..." value="<?= e($doc['notes']) ?>" style="font-size:12px;padding:5px 9px;border:1px solid #e2e8f0;border-radius:6px;width:160px;">
                    <select name="doc_status" style="font-size:12px;padding:5px 8px;border:1px solid #e2e8f0;border-radius:6px;">
                        <option value="pending"   <?= $st==='pending'   ?'selected':'' ?>>Pending</option>
                        <option value="submitted" <?= $st==='submitted' ?'selected':'' ?>>Submitted</option>
                        <option value="verified"  <?= $st==='verified'  ?'selected':'' ?>>Verified</option>
                        <option value="rejected"  <?= $st==='rejected'  ?'selected':'' ?>>Rejected</option>
                    </select>
                    <button type="submit" class="btn btn-outline btn-sm">Save</button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Add custom document requirement -->
        <div style="background:#f8fafc;border:1.5px dashed #e2e8f0;border-radius:10px;padding:16px;">
            <div style="font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.05em;margin-bottom:10px;">+ Add Document Requirement</div>
            <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;">
                <input type="hidden" name="action" value="add_document">
                <input type="hidden" name="emp_id" value="<?= $emp['id'] ?>">
                <input type="hidden" name="ob_id" value="<?= $emp['ob_id'] ?>">
                <input type="text" name="doc_type" placeholder="Document type..." required style="flex:1;min-width:140px;font-size:12.5px;padding:7px 10px;border:1px solid #e2e8f0;border-radius:6px;">
                <input type="text" name="doc_name" placeholder="Display name (optional)..." style="flex:1;min-width:140px;font-size:12.5px;padding:7px 10px;border:1px solid #e2e8f0;border-radius:6px;">
                <button type="submit" class="btn btn-outline btn-sm">Add</button>
            </form>
        </div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Close</button>
    </div>
</div>

<!-- Credentials Modal -->
<div class="modal" id="cred_modal_<?= $emp['id'] ?>">
    <div class="modal-header">
        <span class="modal-title">🔑 Employee Portal Account — <?= e($emp['first_name'].' '.$emp['last_name']) ?></span>
        <button class="modal-close" onclick="closeModal()">✕</button>
    </div>
    <?php
    $acc = $db->query("SELECT * FROM employee_accounts WHERE employee_id={$emp['id']} LIMIT 1")->fetch_assoc();
    ?>
    <div class="modal-body">

        <?php if ($acc): ?>
        <!-- ── ACCOUNT EXISTS ── -->
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:20px;padding:12px 16px;background:<?= $acc['is_active'] ? '#f0fdf4' : '#fef2f2' ?>;border:1px solid <?= $acc['is_active'] ? '#bbf7d0' : '#fecaca' ?>;border-radius:10px;">
            <span style="font-size:20px;"><?= $acc['is_active'] ? '✅' : '🚫' ?></span>
            <div>
                <div style="font-size:13.5px;font-weight:700;color:<?= $acc['is_active'] ? '#15803d' : '#dc2626' ?>;">Account <?= $acc['is_active'] ? 'Active' : 'Deactivated' ?></div>
                <div style="font-size:12px;color:var(--text-muted,#64748b);">
                    <?php if ($acc['must_change_password']): ?>⚠️ Employee has not yet changed their temporary password.
                    <?php else: ?>✅ Employee has set their own password.<?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Credential display -->
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:20px;">
            <div style="background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:10px;padding:16px;">
                <div style="font-size:10.5px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.07em;margin-bottom:8px;">Username</div>
                <div id="empUsername_<?= $emp['id'] ?>" style="font-family:monospace;font-size:20px;font-weight:800;color:#0f172a;word-break:break-all;"><?= e($acc['username']) ?></div>
            </div>
            <div style="background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:10px;padding:16px;">
                <div style="font-size:10.5px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.07em;margin-bottom:8px;">
                    <?= $acc['must_change_password'] ? 'Temp Password' : 'Password' ?>
                </div>
                <div id="empTempPass_<?= $emp['id'] ?>" style="font-family:monospace;font-size:20px;font-weight:800;color:<?= $acc['must_change_password'] ? '#b45309' : '#15803d' ?>;">
                    <?= $acc['must_change_password'] ? e($acc['temp_password'] ?? '—') : '••••••••' ?>
                </div>
            </div>
        </div>

        <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:12px 14px;margin-bottom:20px;font-size:12.5px;color:#1e40af;line-height:1.7;">
            <strong>Employee Portal URL:</strong><br>
            <code style="background:rgba(37,99,255,.12);border-radius:4px;padding:2px 7px;font-size:12px;">../employee/login.php</code>
            &nbsp;—&nbsp; Last login: <?= $acc['last_login'] ? date('M d, Y g:i A', strtotime($acc['last_login'])) : 'Never' ?>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:20px;">
            <a href="../employee/login.php?u=<?= rawurlencode($acc['username']) ?>&p=<?= rawurlencode($acc['temp_password'] ?? '') ?>&auto=1" target="_blank" class="btn btn-outline" style="flex:1;justify-content:center;gap:8px;border-color:#bfdbfe;background:#eff6ff;color:#1d4ed8;">
                🔗 Open & Prefill Employee Login
            </a>
            <button type="button" class="btn btn-outline" style="flex:1;justify-content:center;gap:8px;border-color:#cbd5e1;background:#f8fafc;color:#1f2937;" onclick="copyCredentialsForEmployee(<?= $emp['id'] ?>)">
                📋 Copy Credentials
            </button>
        </div>

        <!-- Actions -->
        <div style="display:flex;flex-direction:column;gap:10px;">

            <!-- Reset Password -->
            <button type="button" class="btn btn-outline" style="width:100%;justify-content:center;gap:8px;border-color:#fde68a;background:#fffbeb;color:#92400e;" onclick="resetEmployeePassword(<?= $emp['id'] ?>)">
                🔄 Reset Password to Default (Welcome@<?= date('Y') ?>)
            </button>

            <!-- Regenerate -->
            <form method="POST" onsubmit="return confirm('Regenerate credentials? This will update the username and reset the password.');">
                <input type="hidden" name="action" value="generate_credentials">
                <input type="hidden" name="emp_id" value="<?= $emp['id'] ?>">
                <input type="hidden" name="first_name" value="<?= e($emp['first_name']) ?>">
                <input type="hidden" name="last_name"  value="<?= e($emp['last_name'])  ?>">
                <button type="submit" class="btn btn-outline" style="width:100%;justify-content:center;gap:8px;border-color:#bfdbfe;background:#eff6ff;color:#1d4ed8;">
                    🔑 Regenerate Credentials
                </button>
            </form>

            <!-- Activate / Deactivate -->
            <form method="POST" onsubmit="return confirm('<?= $acc['is_active'] ? 'Deactivate this account? Employee will not be able to log in.' : 'Activate this account?' ?>');">
                <input type="hidden" name="action" value="toggle_account">
                <input type="hidden" name="emp_id" value="<?= $emp['id'] ?>">
                <input type="hidden" name="status" value="<?= $acc['is_active'] ? 0 : 1 ?>">
                <button type="submit" class="btn btn-outline" style="width:100%;justify-content:center;gap:8px;border-color:<?= $acc['is_active'] ? '#fecaca' : '#bbf7d0' ?>;background:<?= $acc['is_active'] ? '#fef2f2' : '#f0fdf4' ?>;color:<?= $acc['is_active'] ? '#dc2626' : '#15803d' ?>;">
                    <?= $acc['is_active'] ? '🚫 Deactivate Account' : '✅ Activate Account' ?>
                </button>
            </form>
        </div>

        <?php else: ?>
        <!-- ── NO ACCOUNT YET ── -->
        <div style="text-align:center;padding:28px 20px 20px;">
            <div style="font-size:48px;margin-bottom:12px;">🔑</div>
            <div style="font-size:16px;font-weight:700;color:#0f172a;margin-bottom:6px;">No Account Created Yet</div>
            <div style="font-size:13.5px;color:#64748b;margin-bottom:24px;">Generate login credentials so this employee can access the Employee Portal.</div>

            <div style="background:#f8fafc;border:1.5px dashed #e2e8f0;border-radius:12px;padding:16px;margin-bottom:20px;text-align:left;">
                <div style="font-size:11.5px;font-weight:600;color:#64748b;text-transform:uppercase;letter-spacing:.06em;margin-bottom:10px;">Will be generated:</div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">
                        <div style="font-size:10.5px;color:#94a3b8;font-weight:600;text-transform:uppercase;margin-bottom:4px;">Username</div>
                        <div style="font-family:monospace;font-size:15px;font-weight:700;color:#1d4ed8;">
                            <?= strtolower(preg_replace('/\s+/','',$emp['first_name'])).'.'.strtolower(preg_replace('/\s+/','',$emp['last_name'])) ?>
                        </div>
                    </div>
                    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">
                        <div style="font-size:10.5px;color:#94a3b8;font-weight:600;text-transform:uppercase;margin-bottom:4px;">Temp Password</div>
                        <div style="font-family:monospace;font-size:15px;font-weight:700;color:#b45309;">Welcome@<?= date('Y') ?></div>
                    </div>
                </div>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:20px;">
                <a href="../employee/login.php?u=<?= rawurlencode(strtolower(preg_replace('/\\s+/','',$emp['first_name'])).'.'.strtolower(preg_replace('/\\s+/','',$emp['last_name']))) ?>&p=<?= rawurlencode('Welcome@'.date('Y')) ?>&auto=1" target="_blank" class="btn btn-outline" style="flex:1;justify-content:center;gap:8px;border-color:#bfdbfe;background:#eff6ff;color:#1d4ed8;">
                    🔗 Open & Prefill Employee Login
                </a>
                <button type="button" class="btn btn-outline" style="flex:1;justify-content:center;gap:8px;border-color:#cbd5e1;background:#f8fafc;color:#1f2937;" onclick="copyCredentials('<?= strtolower(preg_replace('/\\s+/','',$emp['first_name'])).'.'.strtolower(preg_replace('/\\s+/','',$emp['last_name'])) ?>', 'Welcome@<?= date('Y') ?>')">
                    📋 Copy Expected Credentials
                </button>
            </div>

            <form method="POST">
                <input type="hidden" name="action" value="generate_credentials">
                <input type="hidden" name="emp_id" value="<?= $emp['id'] ?>">
                <input type="hidden" name="first_name" value="<?= e($emp['first_name']) ?>">
                <input type="hidden" name="last_name"  value="<?= e($emp['last_name'])  ?>">
                <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;font-size:15px;padding:13px;">
                    ✅ Create Employee Portal Account
                </button>
            </form>

            <div style="margin-top:12px;font-size:12px;color:#94a3b8;">
                Employee will be required to change their password on first login.
            </div>
        </div>
        <?php endif; ?>

    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Close</button>
    </div>
</div>

<?php endforeach;

if (empty($erows)): ?>
<div class="card">
    <div class="card-body">
        <div class="empty-state">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
            <h3>No employees found</h3><p>Add your first employee and start the onboarding process.</p>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Process Flow -->
<div class="card">
    <div class="card-header"><span class="card-title">Process Flow — New Hire Onboarding</span></div>
    <div class="card-body">
        <div class="steps-list">
            <?php $steps=[
                ['Job Offer',                'HR sends offer letter.'],
                ['Offer Acceptance',         'Candidate accepts job.'],
                ['Employee Record Creation', 'System converts applicant to employee (auto-triggered when marked Hired in Recruitment).'],
                ['ESS Account Creation',     'System auto-provisions portal login credentials (username + temp password).'],
                ['Document Submission',      'Employee submits ID, contracts, government requirements via Documents tracker.'],
                ['Department Assignment',    'Assign to kitchen / front desk / housekeeping.'],
                ['Orientation & Training',   'HR orientation and training schedule completed.'],
                ['Employee Activation',      'All onboarding tasks complete → employee_status = Active, ESS fully enabled.'],
            ];
            foreach ($steps as $i=>[$t,$d]): ?>
            <div class="step-item"><div class="step-num done"><?= $i+1 ?></div><div class="step-content"><div class="step-title"><?= $t ?></div><div class="step-desc"><?= $d ?></div></div></div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ADD EMPLOYEE MODAL -->
<div class="modal" id="addEmpModal">
    <div class="modal-header"><span class="modal-title">Add New Employee</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="add_employee">
    <div class="modal-body">
        <div class="form-grid">
            <div class="form-group"><label>First Name *</label><input type="text" name="first_name" required></div>
            <div class="form-group"><label>Last Name *</label><input type="text" name="last_name" required></div>
            <div class="form-group"><label>Email</label><input type="email" name="email"></div>
            <div class="form-group"><label>Phone</label><input type="tel" name="phone"></div>
            <div class="form-group"><label>Position *</label><input type="text" name="position" required placeholder="e.g. Chef, Waiter, Receptionist"></div>
            <div class="form-group"><label>Department</label>
                <select name="department_id"><option value="">Select...</option>
                <?php foreach ($depts as $d): ?><option value="<?= $d['id'] ?>"><?= e($d['dept_name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label>Employment Type</label>
                <select name="employment_type"><option value="probationary">Probationary</option><option value="regular">Regular</option><option value="contractual">Contractual</option><option value="part_time">Part Time</option></select>
            </div>
            <div class="form-group"><label>Date Hired *</label><input type="date" name="date_hired" required value="<?= date('Y-m-d') ?>"></div>
            <div class="form-group"><label>Salary</label><input type="number" name="salary" step="0.01" placeholder="0.00"></div>
            <div class="form-group"><label>Link from Applicant (optional)</label>
                <select name="applicant_id"><option value="">Not linked</option>
                <?php foreach ($afoptions as $a): ?><option value="<?= $a['id'] ?>"><?= e($a['label']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group full"><label>Address</label><input type="text" name="address"></div>
        </div>
        <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px 14px;font-size:12.5px;color:#1e40af;margin-top:4px;">
            ✅ <strong>Auto-provisioned on save:</strong> Employee record, onboarding checklist, document requirements checklist, and ESS portal account will all be created automatically.
        </div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-primary">Add Employee &amp; Start Onboarding</button>
    </div>
    </form>
</div>

<?php require_once '../includes/footer.php'; ?>