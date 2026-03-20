<?php
// applicants.php - Applicant Management Module
// Handles the full process: Retrieve, Rank, Interview, Evaluate, Background Check
// + Online Application Submission, Profile Storage, HR Dashboard, Profile Page, Recruitment Export

require_once '../includes/db.php';
$page_title = 'Applicant Management';
$current_page = 'applicants';
$base_path = '../';

// ─── AUTO-MIGRATE: existing offer letter fields ───────────────────────────────
$db = getDB();
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS offer_letter TEXT");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS offer_sent_at DATETIME DEFAULT NULL");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS signed_at DATETIME DEFAULT NULL");
$db->query("ALTER TABLE applicants MODIFY status ENUM('pending','shortlisted','rejected','for_hiring','offer_sent','hired','new_applicant','under_review','archived') DEFAULT 'new_applicant'");

// ─── AUTO-MIGRATE: new module tables ─────────────────────────────────────────
$db->query("CREATE TABLE IF NOT EXISTS job_positions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    department VARCHAR(100),
    description TEXT,
    is_active TINYINT(1) DEFAULT 1,
    created_at DATETIME DEFAULT NOW()
)");

$db->query("CREATE TABLE IF NOT EXISTS applicant_documents (
    document_id INT AUTO_INCREMENT PRIMARY KEY,
    applicant_id INT NOT NULL,
    resume_file VARCHAR(255),
    cover_letter_file VARCHAR(255),
    uploaded_at DATETIME DEFAULT NOW(),
    FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
)");

$db->query("CREATE TABLE IF NOT EXISTS applicant_notes (
    note_id INT AUTO_INCREMENT PRIMARY KEY,
    applicant_id INT NOT NULL,
    note_text TEXT NOT NULL,
    created_by VARCHAR(100),
    created_at DATETIME DEFAULT NOW(),
    FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
)");

// Extend applicants table with new module columns
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS full_name VARCHAR(255)");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS address TEXT");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS education TEXT");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS work_experience TEXT");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS application_status ENUM('new_applicant','under_review','archived') DEFAULT 'new_applicant'");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS transferred_to_recruitment TINYINT(1) DEFAULT 0");
$db->query("ALTER TABLE applicants ADD COLUMN IF NOT EXISTS transferred_at DATETIME DEFAULT NULL");

// Ensure upload directory exists
$uploadDir = __DIR__ . '/../uploads/applicants/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// ─── HELPER ──────────────────────────────────────────────────────────────────
function generateApplicantId($db) {
    $year = date('Y');
    $rand = str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
    $id   = 'APP-' . $year . '-' . $rand;
    $safe = $db->real_escape_string($id);
    while ($db->query("SELECT id FROM applicants WHERE applicant_no='$safe' LIMIT 1")->num_rows > 0) {
        $rand = str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
        $id   = 'APP-' . $year . '-' . $rand;
        $safe = $db->real_escape_string($id);
    }
    return $id;
}

function uploadFile($fileKey, $uploadDir) {
    if (empty($_FILES[$fileKey]['name'])) return null;
    $allowed = ['pdf','doc','docx','jpg','jpeg','png'];
    $ext     = strtolower(pathinfo($_FILES[$fileKey]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed)) return null;
    $filename = uniqid('file_', true) . '.' . $ext;
    $dest     = $uploadDir . $filename;
    if (move_uploaded_file($_FILES[$fileKey]['tmp_name'], $dest)) {
        return $filename;
    }
    return null;
}

// ─── POST HANDLERS ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'submit_application') {
        $db        = getDB();
        $full_name = trim($_POST['full_name'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $phone     = trim($_POST['phone'] ?? '');
        $address   = trim($_POST['address'] ?? '');
        $education = trim($_POST['education'] ?? '');
        $work_exp  = trim($_POST['work_experience'] ?? '');
        $position  = trim($_POST['position_applied'] ?? '');
        $parts      = explode(' ', $full_name, 2);
        $first_name = $db->real_escape_string($parts[0] ?? '');
        $last_name  = $db->real_escape_string($parts[1] ?? '');
        $app_no     = generateApplicantId($db);
        $fn  = $db->real_escape_string($full_name);
        $em  = $db->real_escape_string($email);
        $ph  = $db->real_escape_string($phone);
        $ad  = $db->real_escape_string($address);
        $edu = $db->real_escape_string($education);
        $we  = $db->real_escape_string($work_exp);
        $pos = $db->real_escape_string($position);
        $ano = $db->real_escape_string($app_no);
        $db->query("INSERT INTO applicants
            (applicant_no, first_name, last_name, full_name, email, phone, address,
             education, work_experience, position_applied, application_date,
             status, application_status)
            VALUES
            ('$ano','$first_name','$last_name','$fn','$em','$ph','$ad',
             '$edu','$we','$pos',CURDATE(),
             'new_applicant','new_applicant')");
        $new_id = $db->insert_id;
        $resume_file       = uploadFile('resume', $uploadDir);
        $cover_letter_file = uploadFile('cover_letter', $uploadDir);
        if ($resume_file || $cover_letter_file) {
            $rf  = $db->real_escape_string($resume_file ?? '');
            $clf = $db->real_escape_string($cover_letter_file ?? '');
            $db->query("INSERT INTO applicant_documents (applicant_id, resume_file, cover_letter_file)
                        VALUES ($new_id, " . ($rf ? "'$rf'" : "NULL") . ", " . ($clf ? "'$clf'" : "NULL") . ")");
        }
        header('Location: applicants.php?view=apply_success&app_no=' . urlencode($app_no));
        exit;
    }

    if ($action === 'add_note') {
        $applicant_id = (int)($_POST['applicant_id'] ?? 0);
        $note_text    = trim($_POST['note_text'] ?? '');
        $created_by   = trim($_POST['created_by'] ?? 'HR');
        if ($applicant_id && $note_text) {
            $db   = getDB();
            $nt   = $db->real_escape_string($note_text);
            $cb   = $db->real_escape_string($created_by);
            $db->query("INSERT INTO applicant_notes (applicant_id, note_text, created_by)
                        VALUES ($applicant_id, '$nt', '$cb')");
        }
        header('Location: applicants.php?view=profile&id=' . $applicant_id . '&msg=note_added');
        exit;
    }

    if ($action === 'update_app_status') {
        $applicant_id      = (int)($_POST['applicant_id'] ?? 0);
        $application_status = $db->real_escape_string($_POST['application_status'] ?? 'new_applicant');
        $db = getDB();
        $db->query("UPDATE applicants SET application_status='$application_status', status='$application_status'
                    WHERE id=$applicant_id");
        header('Location: applicants.php?view=profile&id=' . $applicant_id . '&msg=status_updated');
        exit;
    }

    if ($action === 'edit_applicant') {
        $applicant_id = (int)($_POST['applicant_id'] ?? 0);
        $db           = getDB();
        $full_name = $db->real_escape_string(trim($_POST['full_name'] ?? ''));
        $email     = $db->real_escape_string(trim($_POST['email'] ?? ''));
        $phone     = $db->real_escape_string(trim($_POST['phone'] ?? ''));
        $address   = $db->real_escape_string(trim($_POST['address'] ?? ''));
        $education = $db->real_escape_string(trim($_POST['education'] ?? ''));
        $work_exp  = $db->real_escape_string(trim($_POST['work_experience'] ?? ''));
        $position  = $db->real_escape_string(trim($_POST['position_applied'] ?? ''));
        $parts      = explode(' ', $_POST['full_name'] ?? '', 2);
        $first_name = $db->real_escape_string($parts[0] ?? '');
        $last_name  = $db->real_escape_string($parts[1] ?? '');
        $db->query("UPDATE applicants SET
            full_name='$full_name', first_name='$first_name', last_name='$last_name',
            email='$email', phone='$phone', address='$address',
            education='$education', work_experience='$work_exp',
            position_applied='$position'
            WHERE id=$applicant_id");
        $resume_file = uploadFile('resume', $uploadDir);
        if ($resume_file) {
            $rf = $db->real_escape_string($resume_file);
            $existing = $db->query("SELECT document_id FROM applicant_documents WHERE applicant_id=$applicant_id LIMIT 1");
            if ($existing && $existing->num_rows > 0) {
                $db->query("UPDATE applicant_documents SET resume_file='$rf' WHERE applicant_id=$applicant_id");
            } else {
                $db->query("INSERT INTO applicant_documents (applicant_id, resume_file) VALUES ($applicant_id, '$rf')");
            }
        }
        header('Location: applicants.php?view=profile&id=' . $applicant_id . '&msg=profile_updated');
        exit;
    }

    if ($action === 'transfer_to_recruitment') {
        $applicant_id = (int)($_POST['applicant_id'] ?? 0);
        $db           = getDB();
        $db->query("UPDATE applicants SET
            transferred_to_recruitment=1,
            transferred_at=NOW(),
            status='pending',
            application_status='under_review'
            WHERE id=$applicant_id");
        $db->query("INSERT IGNORE INTO recruitment_pipeline (applicant_id, stage, stage_date, notes)
                    VALUES ($applicant_id, 'new', NOW(), 'Transferred from Applicant Management')");
        header('Location: applicants.php?view=profile&id=' . $applicant_id . '&msg=transferred');
        exit;
    }

    if ($action === 'save_position') {
        $db         = getDB();
        $pos_id     = (int)($_POST['position_id'] ?? 0);
        $title      = $db->real_escape_string(trim($_POST['title'] ?? ''));
        $department = $db->real_escape_string(trim($_POST['department'] ?? ''));
        $description = $db->real_escape_string(trim($_POST['description'] ?? ''));
        $is_active  = isset($_POST['is_active']) ? 1 : 0;
        if ($pos_id > 0) {
            $db->query("UPDATE job_positions SET title='$title', department='$department',
                        description='$description', is_active=$is_active WHERE id=$pos_id");
        } else {
            $db->query("INSERT INTO job_positions (title, department, description, is_active)
                        VALUES ('$title','$department','$description',$is_active)");
        }
        header('Location: applicants.php?view=positions&msg=position_saved');
        exit;
    }

    if ($action === 'archive_old') {
        $db   = getDB();
        $days = (int)($_POST['days_old'] ?? 180);
        $db->query("UPDATE applicants SET application_status='archived', status='archived'
                    WHERE application_date < DATE_SUB(CURDATE(), INTERVAL $days DAY)
                    AND status NOT IN ('hired','for_hiring','offer_sent','shortlisted')");
        $affected = $db->affected_rows;
        header('Location: applicants.php?view=admin&msg=archived&count=' . $affected);
        exit;
    }

    if ($action === 'export_csv') {
        $db     = getDB();
        $filter = $db->real_escape_string($_POST['export_status'] ?? '');
        $where  = $filter ? "WHERE a.application_status='$filter'" : '';
        $result = $db->query("SELECT a.applicant_no, a.full_name, a.email, a.phone, a.address,
            a.position_applied, a.application_date, a.application_status,
            d.resume_file
            FROM applicants a
            LEFT JOIN applicant_documents d ON d.applicant_id=a.id
            $where
            ORDER BY a.application_date DESC");
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="applicants_export_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Applicant No','Full Name','Email','Phone','Address','Position','Date Applied','Status','Resume File']);
        while ($row = $result->fetch_assoc()) {
            fputcsv($out, [
                $row['applicant_no'], $row['full_name'], $row['email'],
                $row['phone'], $row['address'], $row['position_applied'],
                $row['application_date'], $row['application_status'], $row['resume_file']
            ]);
        }
        fclose($out);
        exit;
    }

    if ($action === 'score_applicant') {
        $applicant_id = (int)$_POST['applicant_id'];
        $score = (float)$_POST['screening_score'];
        $notes = trim($_POST['ranking_notes'] ?? '');
        $status = $score >= 74 ? 'shortlisted' : 'rejected';
        $db = getDB();
        $stmt = $db->prepare("UPDATE applicants SET screening_score = ?, ranking_notes = ?, status = ? WHERE id = ?");
        $stmt->bind_param("dssi", $score, $notes, $status, $applicant_id);
        $stmt->execute();
        header('Location: applicants.php?msg=scored');
        exit;
    }

    if ($action === 'schedule_interview') {
        $applicant_id = (int)$_POST['applicant_id'];
        $interview_date = $_POST['interview_date'];
        $interviewer_id = (int)$_POST['interviewer_id'];
        $notes = trim($_POST['notes'] ?? '');
        $db = getDB();
        $stmt = $db->prepare("UPDATE applicants SET interview_date = ?, interviewer_id = ?, notes = CONCAT(IFNULL(notes, ''), '\nInterview scheduled: ', ?), status = 'shortlisted' WHERE id = ?");
        $stmt->bind_param("sisi", $interview_date, $interviewer_id, $notes, $applicant_id);
        $stmt->execute();
        $stmt = $db->prepare("UPDATE recruitment_pipeline SET stage = 'screened', stage_date = NOW(), notes = CONCAT(IFNULL(notes, ''), ' Interview scheduled') WHERE applicant_id = ?");
        $stmt->bind_param("i", $applicant_id);
        $stmt->execute();
        header('Location: applicants.php?msg=scheduled');
        exit;
    }

    if ($action === 'evaluate_interview') {
        $applicant_id = (int)$_POST['applicant_id'];
        $attitude = (float)$_POST['interview_attitude'];
        $skills   = (float)$_POST['interview_skills'];
        $comm     = (float)$_POST['interview_comm'];
        $notes    = trim($_POST['interview_notes'] ?? '');
        $overall_score = round(($attitude + $skills + $comm) / 3, 1);
        $status = $overall_score >= 6 ? 'for_hiring' : 'shortlisted';
        $db = getDB();
        $stmt = $db->prepare("UPDATE applicants SET interview_attitude = ?, interview_skills = ?, interview_comm = ?, interview_score = ?, interview_notes = ?, status = ? WHERE id = ?");
        $stmt->bind_param("ddddssi", $attitude, $skills, $comm, $overall_score, $notes, $status, $applicant_id);
        $stmt->execute();
        $stmt = $db->prepare("UPDATE recruitment_pipeline SET stage = 'interviewed', stage_date = NOW(), notes = CONCAT(IFNULL(notes, ''), ' Score: ', ?) WHERE applicant_id = ?");
        $stmt->bind_param("di", $overall_score, $applicant_id);
        $stmt->execute();
        header('Location: applicants.php?msg=evaluated');
        exit;
    }

    if ($action === 'background_check') {
        $applicant_id     = (int)$_POST['applicant_id'];
        $status           = $_POST['bg_check_status'];
        $notes            = trim($_POST['bg_check_notes'] ?? '');
        $applicant_status = $status === 'passed' ? 'offer_sent' : 'rejected';
        $pipeline_stage   = $status === 'passed' ? 'offer_sent' : 'rejected';
        $db = getDB();
        if ($status === 'passed') {
            $posName = '';
            $rr = $db->query("SELECT position_applied FROM applicants WHERE id=$applicant_id");
            if ($rr) { $posName = $db->real_escape_string($rr->fetch_assoc()['position_applied'] ?? ''); }
            $offer = "Dear Candidate,\n\nWe are pleased to offer you the position of " . ($posName ?: 'the role') .
                     " at our company. Please review and sign to accept.";
            $stmt = $db->prepare("UPDATE applicants SET bg_check_status = ?, bg_check_date = CURDATE(), bg_check_notes = ?, status = ?, offer_letter = ?, offer_sent_at = NOW() WHERE id = ?");
            $stmt->bind_param("ssssi", $status, $notes, $applicant_status, $offer, $applicant_id);
        } else {
            $stmt = $db->prepare("UPDATE applicants SET bg_check_status = ?, bg_check_date = CURDATE(), bg_check_notes = ?, status = ? WHERE id = ?");
            $stmt->bind_param("sssi", $status, $notes, $applicant_status, $applicant_id);
        }
        $stmt->execute();
        $stmt = $db->prepare("UPDATE recruitment_pipeline SET stage = ?, stage_date = NOW(), notes = CONCAT(IFNULL(notes, ''), ' BG Check: ', ?) WHERE applicant_id = ?");
        $stmt->bind_param("ssi", $pipeline_stage, $status, $applicant_id);
        $stmt->execute();
        header('Location: applicants.php?msg=bg_checked');
        exit;
    }

    if ($action === 'pull_from_recruitment') {
        $db = getDB();
        $imported = 0;
        $res = $db->query("SELECT ja.*, j.title as job_title FROM job_applications ja LEFT JOIN jobs j ON ja.job_id=j.id");
        while ($r = $res->fetch_assoc()) {
            $email = $db->real_escape_string($r['email']);
            $pos   = $db->real_escape_string($r['job_title'] ?? '');
            $chk   = $db->query("SELECT id FROM applicants WHERE email='$email' AND position_applied='$pos' LIMIT 1");
            if ($chk && $chk->num_rows) continue;
            $name   = trim($r['applicant_name']);
            $parts  = explode(' ', $name, 2);
            $first  = $db->real_escape_string($parts[0] ?? '');
            $last   = $db->real_escape_string($parts[1] ?? '');
            $phone  = $db->real_escape_string($r['phone']);
            $app_no = 'APP-' . date('Y') . '-' . str_pad(rand(1, 999), 3, '0', STR_PAD_LEFT);
            $db->query("INSERT INTO applicants (applicant_no, first_name, last_name, full_name, email, phone, position_applied, department_id, application_date, status, application_status)
                        VALUES ('$app_no','$first','$last','$name','$email','$phone','$pos',NULL,CURDATE(),'pending','new_applicant')");
            $imported++;
        }
        header('Location: applicants.php?msg=pulled&count=' . $imported);
        exit;
    }

    if ($action === 'sign_offer') {
        $applicant_id = (int)$_POST['applicant_id'];
        if (!isset($_POST['accept_offer'])) {
            header('Location: applicants.php?msg=error');
            exit;
        }
        $db = getDB();
        $db->query("UPDATE applicants SET signed_at = NOW(), status = 'hired' WHERE id = $applicant_id");
        $stmt = $db->prepare("UPDATE recruitment_pipeline SET stage='hired', stage_date=NOW(), notes=CONCAT(IFNULL(notes,''),' Offer accepted') WHERE applicant_id=?");
        $stmt->bind_param('i', $applicant_id);
        $stmt->execute();
        header('Location: applicants.php?msg=hired');
        exit;
    }
}

// ─── DETERMINE CURRENT VIEW ───────────────────────────────────────────────────
$view = $_GET['view'] ?? 'dashboard';

// ─── DATA FETCH ───────────────────────────────────────────────────────────────
$db = getDB();

$search          = trim($_GET['search'] ?? '');
$filter_position = trim($_GET['filter_position'] ?? '');
$filter_date_from = trim($_GET['date_from'] ?? '');
$filter_date_to  = trim($_GET['date_to'] ?? '');
$filter_app_status = trim($_GET['filter_app_status'] ?? '');

$where_parts = [];
if ($search) {
    $s = $db->real_escape_string($search);
    $where_parts[] = "(a.full_name LIKE '%$s%' OR a.first_name LIKE '%$s%' OR a.last_name LIKE '%$s%' OR a.email LIKE '%$s%' OR a.applicant_no LIKE '%$s%')";
}
if ($filter_position) {
    $fp = $db->real_escape_string($filter_position);
    $where_parts[] = "a.position_applied='$fp'";
}
if ($filter_date_from) {
    $df = $db->real_escape_string($filter_date_from);
    $where_parts[] = "a.application_date >= '$df'";
}
if ($filter_date_to) {
    $dt = $db->real_escape_string($filter_date_to);
    $where_parts[] = "a.application_date <= '$dt'";
}
if ($filter_app_status) {
    $fas = $db->real_escape_string($filter_app_status);
    $where_parts[] = "a.application_status='$fas'";
}
$where_sql = $where_parts ? 'WHERE ' . implode(' AND ', $where_parts) : '';

$query = "SELECT a.*, d.dept_name, u.full_name as interviewer_name,
          j.job_title as vacancy_title,
          doc.resume_file, doc.cover_letter_file,
          CASE
            WHEN a.screening_score >= 90 THEN '🥇'
            WHEN a.screening_score >= 80 THEN '🥈'
            WHEN a.screening_score >= 70 THEN '🥉'
            ELSE ''
          END as medal
          FROM applicants a
          LEFT JOIN departments d ON a.department_id = d.id
          LEFT JOIN users u ON a.interviewer_id = u.id
          LEFT JOIN job_vacancies j ON a.vacancy_id = j.id
          LEFT JOIN applicant_documents doc ON doc.applicant_id = a.id
          $where_sql
          ORDER BY a.application_date DESC, a.screening_score DESC";

$result     = $db->query($query);
$applicants = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];

$counts = [];
$cr = $db->query("SELECT status, COUNT(*) as c FROM applicants GROUP BY status");
if ($cr) while ($r = $cr->fetch_assoc()) $counts[$r['status']] = $r['c'];

$app_status_counts = [];
$acr = $db->query("SELECT application_status, COUNT(*) as c FROM applicants GROUP BY application_status");
if ($acr) while ($r = $acr->fetch_assoc()) $app_status_counts[$r['application_status']] = $r['c'];

$positions_result = $db->query("SELECT * FROM job_positions ORDER BY is_active DESC, title ASC");
$job_positions    = $positions_result ? $positions_result->fetch_all(MYSQLI_ASSOC) : [];

$pos_res     = $db->query("SELECT DISTINCT position_applied FROM applicants WHERE position_applied != '' ORDER BY position_applied");
$pos_options = $pos_res ? $pos_res->fetch_all(MYSQLI_ASSOC) : [];

$interviewers     = $db->query("SELECT id, full_name FROM users WHERE role IN ('hr_manager', 'supervisor') ORDER BY full_name");
$interviewer_list = $interviewers ? $interviewers->fetch_all(MYSQLI_ASSOC) : [];

$profile_applicant = null;
$profile_notes     = [];
if ($view === 'profile' && isset($_GET['id'])) {
    $pid = (int)$_GET['id'];
    $pr  = $db->query("SELECT a.*, d.dept_name, doc.resume_file, doc.cover_letter_file
                       FROM applicants a
                       LEFT JOIN departments d ON a.department_id=d.id
                       LEFT JOIN applicant_documents doc ON doc.applicant_id=a.id
                       WHERE a.id=$pid LIMIT 1");
    if ($pr) $profile_applicant = $pr->fetch_assoc();
    $nr = $db->query("SELECT * FROM applicant_notes WHERE applicant_id=$pid ORDER BY created_at DESC");
    if ($nr) $profile_notes = $nr->fetch_all(MYSQLI_ASSOC);
}

$messages = [
    'scored'          => 'Applicant scored and ranked successfully!',
    'scheduled'       => 'Interview scheduled successfully!',
    'evaluated'       => 'Interview evaluated successfully!',
    'bg_checked'      => 'Background check updated successfully!',
    'pulled'          => 'Applicants pulled from job portal!',
    'hired'           => 'Congratulations! Applicant has been marked as hired.',
    'error'           => 'You must accept the offer to sign.',
    'note_added'      => 'Note added successfully.',
    'status_updated'  => 'Applicant status updated.',
    'profile_updated' => 'Profile updated successfully.',
    'transferred'     => 'Applicant transferred to Recruitment Module.',
    'position_saved'  => 'Job position saved.',
    'archived'        => 'Old applications archived.',
];
$msg = $_GET['msg'] ?? '';

require_once '../includes/header.php';
?>

<style>
/* ══════════════════════════════════════════════════
   APPLICANT MANAGEMENT — Redesigned UI
   Inherits global design tokens from style.css
   ══════════════════════════════════════════════════ */

/* ── Page header bar ──────────────────────────── */
.page-hero {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 28px;
    flex-wrap: wrap;
}
.page-hero-title {
    font-family: 'Sora', var(--font-display, sans-serif);
    font-size: 22px;
    font-weight: 800;
    color: var(--gray-800, #1e293b);
    letter-spacing: -.4px;
}
.page-hero-sub {
    font-size: 13px;
    color: var(--gray-400, #94a3b8);
    margin-top: 3px;
}
.hero-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }

/* ── Status pill tabs ─────────────────────────── */
.status-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
    margin-bottom: 24px;
}
.status-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 12px;
    border-radius: 9999px;
    font-size: 12px;
    font-weight: 600;
    border: 1.5px solid transparent;
    cursor: default;
    transition: all .18s ease;
}
.status-pill .pill-count {
    font-size: 11px;
    font-weight: 800;
    padding: 1px 6px;
    border-radius: 9999px;
    background: rgba(0,0,0,.08);
}
.sp-pending      { background:#fef3c7; color:#92400e; border-color:#fde68a; }
.sp-shortlisted  { background:var(--indigo-100,#e0e7ff); color:var(--indigo-700,#312aab); border-color:var(--indigo-200,#c7d2fe); }
.sp-for_hiring   { background:#d1fae5; color:#065f46; border-color:#6ee7b7; }
.sp-offer_sent   { background:#cffafe; color:#155e75; border-color:#67e8f9; }
.sp-hired        { background:#d1fae5; color:#065f46; border-color:#6ee7b7; }
.sp-rejected     { background:var(--danger-light,#fee2e2); color:#991b1b; border-color:#fca5a5; }
.sp-new_applicant{ background:var(--violet-100,#ede9fe); color:#4c1d95; border-color:var(--violet-400,#a78bfa); }
.sp-under_review { background:#fef9c3; color:#713f12; border-color:#fde047; }
.sp-archived     { background:var(--gray-100,#f1f5f9); color:var(--gray-600,#475569); border-color:var(--gray-300,#cbd5e1); }

/* ── Nav Tabs ─────────────────────────────────── */
.module-tabs {
    display: flex;
    gap: 0;
    margin-bottom: 24px;
    border-bottom: 2px solid var(--gray-200, #e2e8f0);
    overflow-x: auto;
}
.module-tab {
    padding: 10px 20px;
    border: none;
    background: none;
    font-size: 13.5px;
    font-weight: 500;
    color: var(--gray-500, #64748b);
    cursor: pointer;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    text-decoration: none;
    display: inline-block;
    white-space: nowrap;
    transition: all .18s ease;
    font-family: inherit;
}
.module-tab:hover { color: var(--indigo-600, #4338ca); }
.module-tab.active {
    color: var(--indigo-600, #4338ca);
    border-bottom-color: var(--indigo-600, #4338ca);
    font-weight: 600;
}

/* ── Flash / Alert messages ───────────────────── */
.flash-bar {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 18px;
    border-radius: var(--radius-sm, 8px);
    font-size: 13.5px;
    font-weight: 500;
    margin-bottom: 20px;
    animation: slideDown .25s ease;
}
@keyframes slideDown { from { opacity:0; transform:translateY(-8px); } to { opacity:1; transform:translateY(0); } }
.flash-success { background: #d1fae5; color: #065f46; border-left: 3px solid #10b981; }
.flash-error   { background: var(--danger-light,#fee2e2); color: #991b1b; border-left: 3px solid var(--danger,#ef4444); }
.flash-info    { background: var(--indigo-50,#eef2ff); color: var(--indigo-700,#312aab); border-left: 3px solid var(--indigo-500,#6366f1); }

/* ── Filter toolbar ───────────────────────────── */
.filter-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: flex-end;
    padding: 16px 20px;
    background: var(--gray-50, #f8fafc);
    border: 1px solid var(--gray-200, #e2e8f0);
    border-radius: var(--radius, 12px);
    margin-bottom: 18px;
}
.filter-field {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}
.filter-field label {
    font-size: 11px;
    font-weight: 600;
    color: var(--gray-500, #64748b);
    text-transform: uppercase;
    letter-spacing: .06em;
}
.filter-field input,
.filter-field select {
    height: 36px;
    padding: 0 10px;
    border: 1.5px solid var(--gray-200, #e2e8f0);
    border-radius: var(--radius-sm, 8px);
    font-size: 13px;
    color: var(--gray-700, #334155);
    background: #fff;
    font-family: inherit;
    transition: border-color .18s, box-shadow .18s;
    outline: none;
}
.filter-field input:focus,
.filter-field select:focus {
    border-color: var(--indigo-400, #818cf8);
    box-shadow: 0 0 0 3px rgba(99,102,241,.15);
}
.filter-field.search-field { flex: 1 1 220px; }
.filter-field.search-field input { width: 100%; }
.filter-actions { display: flex; gap: 8px; align-items: flex-end; margin-left: auto; }

/* ── Pull button ──────────────────────────────── */
.pull-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 18px;
    background: linear-gradient(135deg, var(--indigo-600,#4338ca), var(--violet-600,#7c3aed));
    color: #fff;
    border: none;
    border-radius: var(--radius-sm, 8px);
    font-size: 13.5px;
    font-weight: 600;
    cursor: pointer;
    font-family: inherit;
    transition: all .22s ease;
    box-shadow: 0 2px 8px rgba(99,102,241,.3);
    margin-bottom: 18px;
    text-decoration: none;
}
.pull-btn:hover {
    box-shadow: 0 4px 16px rgba(99,102,241,.4);
    transform: translateY(-1px);
}
.pull-btn svg { width: 16px; height: 16px; }

/* ── Main data table ──────────────────────────── */
.data-table-wrap {
    background: #fff;
    border-radius: var(--radius-md, 16px);
    border: 1px solid var(--gray-200, #e2e8f0);
    box-shadow: 0 2px 12px rgba(15,14,42,.06);
    overflow: hidden;
}
.data-table-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px 20px;
    border-bottom: 1px solid var(--gray-100, #f1f5f9);
    gap: 12px;
    flex-wrap: wrap;
}
.data-table-title {
    font-family: 'Sora', sans-serif;
    font-size: 14px;
    font-weight: 700;
    color: var(--gray-800, #1e293b);
    display: flex;
    align-items: center;
    gap: 8px;
}
.data-table-title .count-chip {
    background: var(--indigo-100,#e0e7ff);
    color: var(--indigo-700,#312aab);
    font-size: 11px;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 9999px;
}
.dtable {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 13px;
}
.dtable thead th {
    padding: 10px 14px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .07em;
    color: var(--gray-400, #94a3b8);
    background: var(--gray-50, #f8fafc);
    border-bottom: 1px solid var(--gray-100, #f1f5f9);
    text-align: left;
    white-space: nowrap;
    user-select: none;
}
.dtable tbody tr { transition: background .15s ease; }
.dtable tbody tr:hover { background: var(--indigo-50, #eef2ff); }
.dtable tbody tr + tr td { border-top: 1px solid #f8fafc; }
.dtable td {
    padding: 11px 14px;
    color: var(--gray-600, #475569);
    vertical-align: middle;
}
.dtable td a { color: var(--indigo-600,#4338ca); text-decoration: none; font-weight: 600; }
.dtable td a:hover { text-decoration: underline; }
.dtable .app-no-cell { font-size: 11px; color: var(--gray-400,#94a3b8); font-family: monospace; }
.dtable .name-block strong { font-size: 13.5px; font-weight: 600; color: var(--gray-800,#1e293b); display: block; }
.dtable .name-block span   { font-size: 11.5px; color: var(--gray-400,#94a3b8); }
.dtable .rank-cell { font-weight: 800; font-size: 14px; color: var(--gray-700,#334155); }

/* Score bar */
.score-wrap { display: flex; align-items: center; gap: 8px; }
.score-num  { font-size: 12.5px; font-weight: 700; color: var(--gray-700,#334155); min-width: 36px; }
.score-track {
    flex: 1;
    height: 6px;
    background: var(--gray-100,#f1f5f9);
    border-radius: 9999px;
    overflow: hidden;
    min-width: 48px;
}
.score-fill {
    height: 100%;
    border-radius: 9999px;
    background: linear-gradient(90deg, var(--indigo-500,#6366f1), var(--violet-400,#a78bfa));
    transition: width .5s ease;
}

/* ── Status badges ────────────────────────────── */
.sbadge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 10px;
    border-radius: 9999px;
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
}
.sbadge::before {
    content: '';
    width: 5px; height: 5px;
    border-radius: 50%;
    background: currentColor;
    opacity: .65;
    flex-shrink: 0;
}
.sbadge-pending      { background:#fef3c7; color:#92400e; }
.sbadge-shortlisted  { background:var(--indigo-100,#e0e7ff); color:var(--indigo-700,#312aab); }
.sbadge-rejected     { background:var(--danger-light,#fee2e2); color:#991b1b; }
.sbadge-for_hiring   { background:#d1fae5; color:#065f46; }
.sbadge-offer_sent   { background:#cffafe; color:#155e75; }
.sbadge-hired        { background:#d1fae5; color:#065f46; }
.sbadge-new_applicant{ background:var(--violet-100,#ede9fe); color:#4c1d95; }
.sbadge-under_review { background:#fef9c3; color:#713f12; }
.sbadge-archived     { background:var(--gray-100,#f1f5f9); color:var(--gray-500,#64748b); }
.sbadge-active       { background:#d1fae5; color:#065f46; }
.sbadge-inactive     { background:var(--gray-100,#f1f5f9); color:var(--gray-500,#64748b); }

/* ── Action buttons (inline table) ───────────────── */
.act-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 10px;
    border-radius: 6px;
    font-size: 11.5px;
    font-weight: 600;
    cursor: pointer;
    border: none;
    font-family: inherit;
    transition: all .18s ease;
    text-decoration: none;
    white-space: nowrap;
}
.act-btn:active { transform: scale(.96); }
.act-primary { background: linear-gradient(135deg,var(--indigo-600,#4338ca),var(--violet-500,#8b5cf6)); color:#fff; box-shadow:0 2px 6px rgba(99,102,241,.3); }
.act-primary:hover { box-shadow:0 4px 12px rgba(99,102,241,.4); transform:translateY(-1px); }
.act-success { background: linear-gradient(135deg,#059669,#10b981); color:#fff; box-shadow:0 2px 6px rgba(16,185,129,.3); }
.act-success:hover { box-shadow:0 4px 12px rgba(16,185,129,.4); transform:translateY(-1px); }
.act-warning { background: linear-gradient(135deg,#d97706,#f59e0b); color:#fff; box-shadow:0 2px 6px rgba(245,158,11,.3); }
.act-warning:hover { box-shadow:0 4px 12px rgba(245,158,11,.4); transform:translateY(-1px); }
.act-danger  { background: linear-gradient(135deg,#dc2626,#ef4444); color:#fff; box-shadow:0 2px 6px rgba(239,68,68,.3); }
.act-danger:hover  { box-shadow:0 4px 12px rgba(239,68,68,.4); transform:translateY(-1px); }
.act-ghost   { background: var(--gray-100,#f1f5f9); color:var(--gray-700,#334155); border:1.5px solid var(--gray-200,#e2e8f0); }
.act-ghost:hover { background:var(--gray-200,#e2e8f0); }
.act-btn-sm  { padding: 3px 8px; font-size: 11px; }
.btn-row     { display: flex; flex-wrap: wrap; gap: 5px; }

/* ── Large buttons ────────────────────────────── */
.btn-lg {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 22px;
    border-radius: var(--radius-sm, 8px);
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    border: none;
    font-family: inherit;
    transition: all .22s ease;
    text-decoration: none;
}
.btn-lg:active { transform: scale(.97); }
.btn-primary-lg {
    background: linear-gradient(135deg, var(--indigo-600,#4338ca), var(--violet-600,#7c3aed));
    color: #fff;
    box-shadow: 0 2px 10px rgba(99,102,241,.3);
}
.btn-primary-lg:hover { box-shadow:0 4px 18px rgba(99,102,241,.4); transform:translateY(-1px); }
.btn-outline-lg {
    background: transparent;
    color: var(--indigo-600,#4338ca);
    border: 1.5px solid var(--indigo-200,#c7d2fe);
}
.btn-outline-lg:hover { background:var(--indigo-50,#eef2ff); border-color:var(--indigo-400,#818cf8); }
.btn-ghost-lg {
    background: var(--gray-100,#f1f5f9);
    color: var(--gray-600,#475569);
    border: 1.5px solid var(--gray-200,#e2e8f0);
}
.btn-ghost-lg:hover { background:var(--gray-200,#e2e8f0); }
.btn-success-lg { background:linear-gradient(135deg,#059669,#10b981); color:#fff; box-shadow:0 2px 8px rgba(16,185,129,.3); }
.btn-success-lg:hover { box-shadow:0 4px 16px rgba(16,185,129,.4); transform:translateY(-1px); }
.btn-warning-lg { background:linear-gradient(135deg,#d97706,#f59e0b); color:#fff; box-shadow:0 2px 8px rgba(245,158,11,.3); }
.btn-warning-lg:hover { box-shadow:0 4px 16px rgba(245,158,11,.4); transform:translateY(-1px); }
.btn-danger-lg  { background:linear-gradient(135deg,#dc2626,#ef4444); color:#fff; box-shadow:0 2px 8px rgba(239,68,68,.3); }
.btn-danger-lg:hover  { box-shadow:0 4px 16px rgba(239,68,68,.4); transform:translateY(-1px); }
.btn-block { width:100%; justify-content: center; }

/* ── Modal overlay ────────────────────────────── */
.modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15,14,42,.55);
    backdrop-filter: blur(4px);
    -webkit-backdrop-filter: blur(4px);
    z-index: 1000;
    padding: 24px 16px;
    overflow-y: auto;
    align-items: flex-start;
    justify-content: center;
}
.modal-overlay.show,
.modal-overlay[style*="flex"],
.modal-overlay[style*="block"] { display: flex !important; }
/* Legacy .modal support */
.modal { display: none; position: fixed; inset: 0; background: rgba(15,14,42,.55); backdrop-filter: blur(4px); z-index: 1000; padding: 24px 16px; overflow-y: auto; }
.modal.open { display: flex !important; align-items: flex-start; justify-content: center; }
.modal[style*="flex"] { display: flex !important; align-items: flex-start; justify-content: center; }
.modal-box {
    background: #fff;
    border-radius: var(--radius-lg, 20px);
    width: 100%;
    max-width: 520px;
    margin: auto;
    box-shadow: 0 20px 60px rgba(15,14,42,.22), 0 0 0 1px rgba(255,255,255,.1);
    overflow: hidden;
    animation: modalUp .28s cubic-bezier(.34,1.56,.64,1);
}
.modal-box-lg { max-width: 680px; }
@keyframes modalUp { from{opacity:0;transform:translateY(24px) scale(.97)} to{opacity:1;transform:translateY(0) scale(1)} }
.modal-content {
    background: #fff;
    margin: auto;
    padding: 0;
    border-radius: var(--radius-lg, 20px);
    width: 90%;
    max-width: 520px;
    max-height: 90vh;
    overflow-y: auto;
    animation: modalUp .28s cubic-bezier(.34,1.56,.64,1);
    box-shadow: 0 20px 60px rgba(15,14,42,.22);
}
.modal-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 18px 24px 14px;
    border-bottom: 1px solid var(--gray-100,#f1f5f9);
    background: linear-gradient(135deg, var(--indigo-50,#eef2ff) 0%, #fff 100%);
}
.modal-head h3 {
    font-family: 'Sora', sans-serif;
    font-size: 16px;
    font-weight: 700;
    color: var(--gray-800,#1e293b);
    margin: 0;
}
.modal-close {
    width: 30px; height: 30px;
    background: var(--gray-100,#f1f5f9);
    border: none;
    border-radius: 6px;
    cursor: pointer;
    display: grid;
    place-items: center;
    font-size: 16px;
    color: var(--gray-500,#64748b);
    transition: all .15s;
}
.modal-close:hover { background:var(--danger-light,#fee2e2); color:var(--danger,#ef4444); }
.modal-body { padding: 20px 24px; }
.modal-foot {
    display: flex;
    gap: 10px;
    justify-content: flex-end;
    padding: 12px 24px 20px;
    border-top: 1px solid var(--gray-100,#f1f5f9);
    background: var(--gray-50,#f8fafc);
}

/* ── Form elements ────────────────────────────── */
.fg { margin-bottom: 16px; }
.fg:last-child { margin-bottom: 0; }
.fg label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    color: var(--gray-600,#475569);
    margin-bottom: 5px;
    letter-spacing: .01em;
}
.fg input[type="text"],
.fg input[type="email"],
.fg input[type="number"],
.fg input[type="datetime-local"],
.fg input[type="date"],
.fg input[type="file"],
.fg select,
.fg textarea {
    width: 100%;
    padding: 9px 12px;
    border: 1.5px solid var(--gray-200,#e2e8f0);
    border-radius: var(--radius-sm,8px);
    font-size: 13.5px;
    color: var(--gray-800,#1e293b);
    background: #fff;
    font-family: inherit;
    transition: border-color .18s, box-shadow .18s;
    outline: none;
    box-sizing: border-box;
}
.fg input:focus, .fg select:focus, .fg textarea:focus {
    border-color: var(--indigo-400,#818cf8);
    box-shadow: 0 0 0 3px rgba(99,102,241,.15);
}
.fg textarea { resize: vertical; min-height: 80px; line-height: 1.5; }
.fg select { appearance: none; cursor: pointer; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2394a3b8' stroke-width='2'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E"); background-repeat:no-repeat; background-position:right 10px center; padding-right:30px; }
.fg-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.fg-row .fg { margin-bottom: 0; }
.fg-check label { display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 13.5px; font-weight: 500; }
.fg-check input[type="checkbox"] { width: 16px; height: 16px; accent-color: var(--indigo-600,#4338ca); cursor: pointer; }
.fg-hint { font-size: 11.5px; color: var(--gray-400,#94a3b8); margin-top: 3px; }

/* ── Profile layout ───────────────────────────── */
.profile-header-card {
    background: linear-gradient(135deg, var(--indigo-900,#1a1756) 0%, #12103a 100%);
    border-radius: var(--radius-md,16px);
    padding: 28px 28px 24px;
    margin-bottom: 22px;
    display: flex;
    align-items: center;
    gap: 20px;
    flex-wrap: wrap;
    position: relative;
    overflow: hidden;
}
.profile-header-card::before {
    content:'';
    position:absolute;
    top:-60px; right:-60px;
    width:200px; height:200px;
    border-radius:50%;
    background:radial-gradient(circle,rgba(99,102,241,.25) 0%,transparent 70%);
}
.profile-avatar-lg {
    width: 64px; height: 64px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--indigo-500,#6366f1), var(--violet-400,#a78bfa));
    display: grid; place-items: center;
    font-family: 'Sora', sans-serif;
    font-size: 26px;
    font-weight: 800;
    color: #fff;
    flex-shrink: 0;
    box-shadow: 0 4px 16px rgba(99,102,241,.4);
    border: 3px solid rgba(255,255,255,.2);
}
.profile-meta { flex: 1; min-width: 0; }
.profile-name {
    font-family: 'Sora', sans-serif;
    font-size: 20px;
    font-weight: 800;
    color: #fff;
    letter-spacing: -.3px;
}
.profile-pos  { font-size: 13px; color: rgba(165,180,252,.8); margin-top: 3px; }
.profile-no   { font-size: 11.5px; color: rgba(165,180,252,.55); font-family: monospace; margin-top: 2px; }
.profile-header-actions { display: flex; gap: 8px; margin-left: auto; flex-wrap: wrap; align-items: center; }

.info-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 18px;
    margin-bottom: 22px;
}
.info-card {
    background: #fff;
    border-radius: var(--radius-md,16px);
    border: 1px solid var(--gray-200,#e2e8f0);
    box-shadow: 0 2px 10px rgba(15,14,42,.05);
    overflow: hidden;
}
.info-card-head {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 14px 18px 12px;
    border-bottom: 1px solid var(--gray-100,#f1f5f9);
    background: var(--gray-50,#f8fafc);
}
.info-card-head h3 {
    font-family: 'Sora', sans-serif;
    font-size: 13px;
    font-weight: 700;
    color: var(--gray-700,#334155);
    margin: 0;
}
.info-card-icon {
    width: 26px; height: 26px;
    border-radius: 6px;
    background: var(--indigo-50,#eef2ff);
    display: grid; place-items: center;
}
.info-card-icon svg { width: 13px; height: 13px; stroke: var(--indigo-500,#6366f1); }
.info-card-body { padding: 16px 18px; }
.info-row-item { display: flex; gap: 10px; padding: 7px 0; border-bottom: 1px solid var(--gray-50,#f8fafc); }
.info-row-item:last-child { border-bottom: none; }
.info-row-label { font-size: 11.5px; font-weight: 600; color: var(--gray-400,#94a3b8); min-width: 110px; padding-top: 1px; text-transform: uppercase; letter-spacing: .04em; }
.info-row-val   { font-size: 13px; color: var(--gray-700,#334155); font-weight: 500; flex:1; }

.notes-card {
    background: #fff;
    border-radius: var(--radius-md,16px);
    border: 1px solid var(--gray-200,#e2e8f0);
    box-shadow: 0 2px 10px rgba(15,14,42,.05);
    margin-bottom: 22px;
    overflow: hidden;
}
.notes-card-head { padding: 14px 20px 12px; border-bottom: 1px solid var(--gray-100,#f1f5f9); background: var(--gray-50,#f8fafc); display:flex; align-items:center; gap:8px; }
.notes-card-head h3 { font-family:'Sora',sans-serif; font-size:14px; font-weight:700; color:var(--gray-700,#334155); margin:0; }
.notes-card-body { padding: 18px 20px; }
.note-item-new {
    background: var(--gray-50,#f8fafc);
    border: 1.5px solid var(--gray-200,#e2e8f0);
    border-radius: var(--radius,12px);
    padding: 16px;
    margin-bottom: 12px;
}
.note-text  { font-size: 13.5px; color: var(--gray-700,#334155); line-height: 1.55; }
.note-meta  { font-size: 11px; color: var(--gray-400,#94a3b8); margin-top: 7px; font-weight: 500; display:flex; gap:12px; }
.note-add-form {
    background: #fff;
    border: 1.5px solid var(--gray-200,#e2e8f0);
    border-radius: var(--radius,12px);
    padding: 18px;
    margin-bottom: 18px;
}

/* ── Apply form ───────────────────────────────── */
.apply-wrap {
    max-width: 720px;
    background: #fff;
    border-radius: var(--radius-md,16px);
    border: 1px solid var(--gray-200,#e2e8f0);
    box-shadow: 0 4px 24px rgba(15,14,42,.07);
    overflow: hidden;
}
.apply-head {
    background: linear-gradient(135deg, var(--indigo-900,#1a1756) 0%, #12103a 100%);
    padding: 28px 32px;
    position: relative;
    overflow: hidden;
}
.apply-head::before {
    content:''; position:absolute; top:-40px; right:-40px;
    width:160px; height:160px; border-radius:50%;
    background:radial-gradient(circle,rgba(99,102,241,.25) 0%,transparent 70%);
}
.apply-head h2 { font-family:'Sora',sans-serif; font-size:22px; font-weight:800; color:#fff; letter-spacing:-.3px; margin:0 0 5px; }
.apply-head p  { color:rgba(165,180,252,.75); font-size:13.5px; margin:0; }
.apply-body { padding: 28px 32px; }

/* ── Success banner ───────────────────────────── */
.success-wrap {
    max-width: 520px;
    margin: 40px auto;
    background: #fff;
    border-radius: var(--radius-md,16px);
    border: 1px solid #6ee7b7;
    box-shadow: 0 8px 32px rgba(16,185,129,.12);
    overflow: hidden;
    text-align: center;
}
.success-head {
    background: linear-gradient(135deg, #065f46, #059669);
    padding: 32px 28px;
}
.success-head .success-icon { font-size: 52px; display: block; margin-bottom: 10px; }
.success-head h2 { font-family:'Sora',sans-serif; font-size:22px; font-weight:800; color:#fff; margin:0; }
.success-body  { padding: 24px 28px 28px; }
.success-app-no {
    font-family: 'Sora', monospace;
    font-size: 22px;
    font-weight: 800;
    color: #065f46;
    letter-spacing: 1px;
    background: #d1fae5;
    padding: 10px 20px;
    border-radius: 10px;
    display: inline-block;
    margin: 14px 0;
}
.success-body p { color: var(--gray-500,#64748b); font-size: 13.5px; margin: 8px 0; }

/* ── Admin tools / positions ──────────────────── */
.admin-section {
    background: #fff;
    border-radius: var(--radius-md,16px);
    border: 1px solid var(--gray-200,#e2e8f0);
    box-shadow: 0 2px 10px rgba(15,14,42,.05);
    margin-bottom: 20px;
    overflow: hidden;
}
.admin-section-head {
    padding: 16px 20px 14px;
    border-bottom: 1px solid var(--gray-100,#f1f5f9);
    background: var(--gray-50,#f8fafc);
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.admin-section-head h3 { font-family:'Sora',sans-serif; font-size:14px; font-weight:700; color:var(--gray-800,#1e293b); margin:0; }
.admin-section-body { padding: 20px; }
.stat-mini-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(120px,1fr)); gap: 12px; margin-bottom: 4px; }
.stat-mini {
    background: var(--gray-50,#f8fafc);
    border: 1px solid var(--gray-100,#f1f5f9);
    border-radius: var(--radius,12px);
    padding: 14px 16px;
    text-align: center;
    transition: all .18s ease;
}
.stat-mini:hover { transform:translateY(-2px); box-shadow:0 4px 12px rgba(15,14,42,.08); }
.stat-mini-num   { font-family:'Sora',sans-serif; font-size:26px; font-weight:800; color:var(--gray-800,#1e293b); line-height:1; }
.stat-mini-label { font-size:11.5px; color:var(--gray-400,#94a3b8); margin-top:4px; font-weight:500; }
.positions-tbl { width:100%; border-collapse:separate; border-spacing:0; }
.positions-tbl th { padding:10px 14px; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--gray-400,#94a3b8); background:var(--gray-50,#f8fafc); border-bottom:1px solid var(--gray-100,#f1f5f9); text-align:left; }
.positions-tbl td { padding:11px 14px; font-size:13px; color:var(--gray-600,#475569); vertical-align:middle; border-top:1px solid #f8fafc; }
.positions-tbl tr:hover td { background:var(--indigo-50,#eef2ff); }

/* ── Back link ────────────────────────────────── */
.back-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    font-weight: 600;
    color: var(--indigo-600,#4338ca);
    margin-bottom: 18px;
    text-decoration: none;
    padding: 6px 14px;
    background: var(--indigo-50,#eef2ff);
    border-radius: 9999px;
    border: 1px solid var(--indigo-200,#c7d2fe);
    transition: all .18s ease;
}
.back-link:hover { background: var(--indigo-100,#e0e7ff); transform:translateX(-2px); }

/* ── Responsive ───────────────────────────────── */
@media (max-width: 1024px) { .info-grid { grid-template-columns: 1fr; } }
@media (max-width: 768px)  { .fg-row { grid-template-columns: 1fr; } .apply-body,.apply-head { padding: 20px; } .filter-toolbar { padding: 12px; } }
@media (max-width: 580px)  { .profile-header-card { flex-direction: column; align-items: flex-start; } .hero-actions,.profile-header-actions { width:100%; } }
</style>

<?php /* ── PHP helpers for badge class mapping ── */ ?>
<?php
function sbadgeClass($s) {
    $map = ['pending'=>'sbadge-pending','shortlisted'=>'sbadge-shortlisted','rejected'=>'sbadge-rejected',
            'for_hiring'=>'sbadge-for_hiring','offer_sent'=>'sbadge-offer_sent','hired'=>'sbadge-hired',
            'active'=>'sbadge-active','inactive'=>'sbadge-inactive',
            'new_applicant'=>'sbadge-new_applicant','under_review'=>'sbadge-under_review','archived'=>'sbadge-archived'];
    return $map[$s] ?? 'sbadge-archived';
}
function initials($name) {
    $parts = array_filter(explode(' ', trim($name)));
    if (count($parts) >= 2) return strtoupper(substr(reset($parts),0,1).substr(end($parts),0,1));
    return strtoupper(substr($name,0,2));
}
?>

<!-- ══════════════════════════════════════════════
     MODULE TABS
     ══════════════════════════════════════════════ -->


<!-- Flash messages -->
<?php if ($msg && isset($messages[$msg])): ?>
<div class="flash-bar flash-success">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
    <?= htmlspecialchars($messages[$msg]) ?>
    <?php if ($msg==='pulled'): ?> — <strong><?= intval($_GET['count']??0) ?> imported</strong><?php endif; ?>
    <?php if ($msg==='archived'): ?> — <strong><?= intval($_GET['count']??0) ?> records</strong><?php endif; ?>
</div>
<?php endif; ?>
<?php if ($msg==='bg_checked'): ?>
<div class="flash-bar flash-success">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
    Offer letter generated and sent!
</div>
<?php endif; ?>
<?php if ($msg==='error'): ?>
<div class="flash-bar flash-error">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
    <?= htmlspecialchars($messages[$msg]) ?>
</div>
<?php endif; ?>


<?php /* ════════════════════════════════════════════
       VIEW: ONLINE APPLICATION FORM
       ════════════════════════════════════════════ */
if ($view === 'apply'): ?>

<div class="apply-wrap">
    <div class="apply-head">
        <h2>Job Application Form</h2>
        <p>Fill in your details below to apply. Fields marked * are required.</p>
    </div>
    <div class="apply-body">
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="submit_application">
            <div class="fg-row">
                <div class="fg">
                    <label>Full Name *</label>
                    <input type="text" name="full_name" required placeholder="Juan dela Cruz">
                </div>
                <div class="fg">
                    <label>Email Address *</label>
                    <input type="email" name="email" required placeholder="you@email.com">
                </div>
            </div>
            <div class="fg-row">
                <div class="fg">
                    <label>Contact Number *</label>
                    <input type="text" name="phone" required placeholder="+63 9XX XXX XXXX">
                </div>
                <div class="fg">
                    <label>Position Applied For *</label>
                    <select name="position_applied" required>
                        <option value="">— Select Position —</option>
                        <?php foreach ($job_positions as $jp): if (!$jp['is_active']) continue; ?>
                            <option value="<?= htmlspecialchars($jp['title']) ?>">
                                <?= htmlspecialchars($jp['title']) ?><?php if ($jp['department']): ?> (<?= htmlspecialchars($jp['department']) ?>)<?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                        <option value="Other">Other / Not listed</option>
                    </select>
                </div>
            </div>
            <div class="fg">
                <label>Address *</label>
                <input type="text" name="address" required placeholder="Street, Barangay, City, Province">
            </div>
            <div class="fg">
                <label>Education Background *</label>
                <textarea name="education" rows="3" required placeholder="e.g. BS Computer Science, University of Santo Tomas, 2020"></textarea>
            </div>
            <div class="fg">
                <label>Work Experience</label>
                <textarea name="work_experience" rows="4" placeholder="List your previous work experience (company, role, duration)..."></textarea>
            </div>
            <div class="fg-row">
                <div class="fg">
                    <label>Resume / CV *</label>
                    <input type="file" name="resume" accept=".pdf,.doc,.docx" required>
                    <div class="fg-hint">PDF, DOC, or DOCX accepted</div>
                </div>
                <div class="fg">
                    <label>Cover Letter <span style="color:var(--gray-400);font-weight:400;">(optional)</span></label>
                    <input type="file" name="cover_letter" accept=".pdf,.doc,.docx">
                    <div class="fg-hint">PDF, DOC, or DOCX accepted</div>
                </div>
            </div>
            <button type="submit" class="btn-lg btn-primary-lg btn-block" style="margin-top:8px;">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2L11 13"/><path d="M22 2L15 22 11 13 2 9l20-7z"/></svg>
                Submit Application
            </button>
        </form>
    </div>
</div>


<?php /* ════════════════════════════════════════════
       VIEW: APPLICATION SUCCESS
       ════════════════════════════════════════════ */
elseif ($view === 'apply_success'): ?>

<div class="success-wrap">
    <div class="success-head">
        <span class="success-icon">✅</span>
        <h2>Application Submitted!</h2>
    </div>
    <div class="success-body">
        <p>Thank you for applying. Your application has been received.</p>
        <div class="success-app-no"><?= htmlspecialchars($_GET['app_no'] ?? '') ?></div>
        <p>Please save your Application Number for your records.<br>HR will contact you for the next steps.</p>
        <a href="applicants.php?view=apply" class="btn-lg btn-primary-lg" style="margin-top:16px; display:inline-flex;">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/></svg>
            Submit Another Application
        </a>
    </div>
</div>


<?php /* ════════════════════════════════════════════
       VIEW: APPLICANT PROFILE PAGE
       ════════════════════════════════════════════ */
elseif ($view === 'profile' && $profile_applicant): ?>

<?php
$pName    = $profile_applicant['full_name'] ?: trim($profile_applicant['first_name'].' '.$profile_applicant['last_name']);
$pInit    = initials($pName);
$pStatus  = $profile_applicant['application_status'] ?: 'new_applicant';
?>

<a href="applicants.php?view=dashboard" class="back-link">
    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
    Back to Dashboard
</a>

<!-- Profile hero header -->
<div class="profile-header-card">
    <div class="profile-avatar-lg"><?= $pInit ?></div>
    <div class="profile-meta">
        <div class="profile-name"><?= htmlspecialchars($pName) ?></div>
        <div class="profile-pos"><?= htmlspecialchars($profile_applicant['position_applied']) ?></div>
        <div class="profile-no"><?= htmlspecialchars($profile_applicant['applicant_no']) ?></div>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <span class="sbadge <?= sbadgeClass($pStatus) ?>" style="font-size:13px;padding:5px 14px;">
            <?= ucfirst(str_replace('_',' ',$pStatus)) ?>
        </span>
        <?php if ($profile_applicant['transferred_to_recruitment']): ?>
            <span class="sbadge sbadge-for_hiring" style="font-size:12px;">Transferred ✓</span>
        <?php endif; ?>
    </div>
    <div class="profile-header-actions">
        <?php if (!$profile_applicant['transferred_to_recruitment']): ?>
            <form method="POST">
                <input type="hidden" name="action" value="transfer_to_recruitment">
                <input type="hidden" name="applicant_id" value="<?= $profile_applicant['id'] ?>">
                <button type="submit" class="btn-lg btn-success-lg" onclick="return confirm('Transfer this applicant to the Recruitment Module?')">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                    Transfer to Recruitment
                </button>
            </form>
        <?php endif; ?>
        <button class="btn-lg btn-outline-lg" onclick="openModal('editModal')">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
            Edit Profile
        </button>
    </div>
</div>

<!-- Info grid -->
<div class="info-grid">

    <!-- Personal Info -->
    <div class="info-card">
        <div class="info-card-head">
            <div class="info-card-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></div>
            <h3>Personal Information</h3>
        </div>
        <div class="info-card-body">
            <div class="info-row-item"><div class="info-row-label">App No.</div><div class="info-row-val" style="font-family:monospace;"><?= htmlspecialchars($profile_applicant['applicant_no']) ?></div></div>
            <div class="info-row-item"><div class="info-row-label">Email</div><div class="info-row-val"><?= htmlspecialchars($profile_applicant['email']) ?></div></div>
            <div class="info-row-item"><div class="info-row-label">Phone</div><div class="info-row-val"><?= htmlspecialchars($profile_applicant['phone']) ?></div></div>
            <div class="info-row-item"><div class="info-row-label">Address</div><div class="info-row-val"><?= nl2br(htmlspecialchars($profile_applicant['address'] ?? '—')) ?></div></div>
            <div class="info-row-item"><div class="info-row-label">Position</div><div class="info-row-val"><?= htmlspecialchars($profile_applicant['position_applied']) ?></div></div>
            <div class="info-row-item"><div class="info-row-label">Date Applied</div><div class="info-row-val"><?= htmlspecialchars($profile_applicant['application_date']) ?></div></div>
        </div>
    </div>

    <!-- Qualifications -->
    <div class="info-card">
        <div class="info-card-head">
            <div class="info-card-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg></div>
            <h3>Qualifications</h3>
        </div>
        <div class="info-card-body">
            <div class="info-row-item" style="flex-direction:column;gap:4px;">
                <div class="info-row-label">Education</div>
                <div class="info-row-val" style="white-space:pre-line;"><?= htmlspecialchars($profile_applicant['education'] ?? '—') ?></div>
            </div>
            <div class="info-row-item" style="flex-direction:column;gap:4px;">
                <div class="info-row-label">Work Experience</div>
                <div class="info-row-val" style="white-space:pre-line;"><?= htmlspecialchars($profile_applicant['work_experience'] ?? '—') ?></div>
            </div>
        </div>
    </div>

    <!-- Documents -->
    <div class="info-card">
        <div class="info-card-head">
            <div class="info-card-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></div>
            <h3>Documents</h3>
        </div>
        <div class="info-card-body">
            <?php if ($profile_applicant['resume_file']): ?>
            <div class="info-row-item">
                <div class="info-row-label">Resume / CV</div>
                <div class="info-row-val">
                    <a href="<?= $base_path ?>uploads/applicants/<?= urlencode($profile_applicant['resume_file']) ?>" target="_blank" class="act-btn act-primary">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        Download Resume
                    </a>
                </div>
            </div>
            <?php else: ?>
            <div class="info-row-item"><div class="info-row-label">Resume</div><div class="info-row-val" style="color:var(--gray-400);">No file uploaded</div></div>
            <?php endif; ?>
            <?php if ($profile_applicant['cover_letter_file']): ?>
            <div class="info-row-item">
                <div class="info-row-label">Cover Letter</div>
                <div class="info-row-val">
                    <a href="<?= $base_path ?>uploads/applicants/<?= urlencode($profile_applicant['cover_letter_file']) ?>" target="_blank" class="act-btn act-warning">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        Download Cover Letter
                    </a>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Update Status -->
    <div class="info-card">
        <div class="info-card-head">
            <div class="info-card-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg></div>
            <h3>Update Status</h3>
        </div>
        <div class="info-card-body">
            <form method="POST">
                <input type="hidden" name="action" value="update_app_status">
                <input type="hidden" name="applicant_id" value="<?= $profile_applicant['id'] ?>">
                <div class="fg">
                    <label>Application Status</label>
                    <select name="application_status">
                        <option value="new_applicant" <?= $pStatus==='new_applicant'?'selected':'' ?>>New Applicant</option>
                        <option value="under_review"  <?= $pStatus==='under_review' ?'selected':'' ?>>Under Review</option>
                        <option value="archived"      <?= $pStatus==='archived'     ?'selected':'' ?>>Archived</option>
                    </select>
                </div>
                <button type="submit" class="btn-lg btn-warning-lg btn-block">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.5"/></svg>
                    Update Status
                </button>
            </form>
        </div>
    </div>

</div>

<!-- HR Notes -->
<div class="notes-card">
    <div class="notes-card-head">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--indigo-500,#6366f1)" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
        <h3>HR Notes</h3>
    </div>
    <div class="notes-card-body">
        <!-- Add note form -->
        <div class="note-add-form">
            <form method="POST">
                <input type="hidden" name="action" value="add_note">
                <input type="hidden" name="applicant_id" value="<?= $profile_applicant['id'] ?>">
                <div class="fg-row" style="margin-bottom:12px;">
                    <div class="fg">
                        <label>Your Name</label>
                        <input type="text" name="created_by" placeholder="e.g. Maria Santos" required>
                    </div>
                    <div style="display:flex;align-items:flex-end;">
                        <button type="submit" class="btn-lg btn-primary-lg" style="width:100%;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                            Add Note
                        </button>
                    </div>
                </div>
                <div class="fg" style="margin:0;">
                    <label>Note</label>
                    <textarea name="note_text" rows="3" required placeholder="Type your internal HR note here..."></textarea>
                </div>
            </form>
        </div>

        <!-- Existing notes -->
        <?php if ($profile_notes): ?>
            <?php foreach ($profile_notes as $note): ?>
            <div class="note-item-new">
                <div class="note-text"><?= nl2br(htmlspecialchars($note['note_text'])) ?></div>
                <div class="note-meta">
                    <span>👤 <?= htmlspecialchars($note['created_by']) ?></span>
                    <span>🕐 <?= htmlspecialchars($note['created_at']) ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div style="text-align:center;padding:24px;color:var(--gray-400);font-size:13.5px;">
                <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:block;margin:0 auto 8px;opacity:.4"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/></svg>
                No notes added yet.
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Edit Profile Modal -->
<div id="editModal" class="modal">
    <div class="modal-content modal-box modal-box-lg">
        <div class="modal-head">
            <h3>Edit Applicant Profile</h3>
            <button class="modal-close" onclick="closeModal('editModal')">✕</button>
        </div>
        <form method="POST" enctype="multipart/form-data">
            <div class="modal-body">
                <input type="hidden" name="action" value="edit_applicant">
                <input type="hidden" name="applicant_id" value="<?= $profile_applicant['id'] ?>">
                <div class="fg-row">
                    <div class="fg">
                        <label>Full Name</label>
                        <input type="text" name="full_name" value="<?= htmlspecialchars($profile_applicant['full_name'] ?: trim($profile_applicant['first_name'].' '.$profile_applicant['last_name'])) ?>" required>
                    </div>
                    <div class="fg">
                        <label>Email</label>
                        <input type="email" name="email" value="<?= htmlspecialchars($profile_applicant['email']) ?>" required>
                    </div>
                </div>
                <div class="fg-row">
                    <div class="fg">
                        <label>Phone</label>
                        <input type="text" name="phone" value="<?= htmlspecialchars($profile_applicant['phone']) ?>">
                    </div>
                    <div class="fg">
                        <label>Position Applied</label>
                        <input type="text" name="position_applied" value="<?= htmlspecialchars($profile_applicant['position_applied']) ?>">
                    </div>
                </div>
                <div class="fg">
                    <label>Address</label>
                    <input type="text" name="address" value="<?= htmlspecialchars($profile_applicant['address'] ?? '') ?>">
                </div>
                <div class="fg">
                    <label>Education</label>
                    <textarea name="education" rows="3"><?= htmlspecialchars($profile_applicant['education'] ?? '') ?></textarea>
                </div>
                <div class="fg">
                    <label>Work Experience</label>
                    <textarea name="work_experience" rows="4"><?= htmlspecialchars($profile_applicant['work_experience'] ?? '') ?></textarea>
                </div>
                <div class="fg">
                    <label>Replace Resume <span style="color:var(--gray-400);font-weight:400;">(optional)</span></label>
                    <input type="file" name="resume" accept=".pdf,.doc,.docx">
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-lg btn-ghost-lg" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" class="btn-lg btn-primary-lg">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                    Save Changes
                </button>
            </div>
        </form>
    </div>
</div>


<?php /* ════════════════════════════════════════════
       VIEW: JOB POSITIONS MANAGEMENT
       ════════════════════════════════════════════ */
elseif ($view === 'positions'): ?>

<div class="page-hero">
    <div>
        <div class="page-hero-title">Job Positions</div>
        <div class="page-hero-sub">Manage available positions shown on the application form</div>
    </div>
    <div class="hero-actions">
        <button class="btn-lg btn-primary-lg" onclick="openModal('addPositionModal')">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            Add Position
        </button>
    </div>
</div>

<div class="data-table-wrap">
    <table class="positions-tbl">
        <thead>
            <tr>
                <th>Title</th>
                <th>Department</th>
                <th>Description</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($job_positions): foreach ($job_positions as $jp): ?>
            <tr>
                <td style="font-weight:600;color:var(--gray-800,#1e293b);"><?= htmlspecialchars($jp['title']) ?></td>
                <td><?= htmlspecialchars($jp['department'] ?? '—') ?></td>
                <td style="max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--gray-500);"><?= htmlspecialchars($jp['description'] ?? '') ?></td>
                <td><span class="sbadge <?= $jp['is_active'] ? 'sbadge-hired' : 'sbadge-archived' ?>"><?= $jp['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                <td>
                    <button class="act-btn act-warning act-btn-sm"
                        onclick="openEditPosition(<?= $jp['id'] ?>,'<?= addslashes($jp['title']) ?>','<?= addslashes($jp['department']) ?>','<?= addslashes($jp['description']) ?>',<?= $jp['is_active'] ?>)">
                        Edit
                    </button>
                </td>
            </tr>
            <?php endforeach; else: ?>
            <tr><td colspan="5" style="text-align:center;padding:28px;color:var(--gray-400);">No positions yet. Add one above.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Add/Edit Position Modal -->
<div id="addPositionModal" class="modal">
    <div class="modal-content modal-box" style="max-width:480px;">
        <div class="modal-head">
            <h3 id="posModalTitle">Add Job Position</h3>
            <button class="modal-close" onclick="closeModal('addPositionModal')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="action" value="save_position">
                <input type="hidden" name="position_id" id="positionId" value="0">
                <div class="fg"><label>Title *</label><input type="text" name="title" id="posTitle" required></div>
                <div class="fg"><label>Department</label><input type="text" name="department" id="posDept" placeholder="e.g. IT, Finance, HR"></div>
                <div class="fg"><label>Description</label><textarea name="description" id="posDesc" rows="3"></textarea></div>
                <div class="fg-check fg"><label><input type="checkbox" name="is_active" id="posActive" checked> Active (visible on application form)</label></div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-lg btn-ghost-lg" onclick="closeModal('addPositionModal')">Cancel</button>
                <button type="submit" class="btn-lg btn-primary-lg">Save Position</button>
            </div>
        </form>
    </div>
</div>


<?php /* ════════════════════════════════════════════
       VIEW: ADMIN TOOLS
       ════════════════════════════════════════════ */
elseif ($view === 'admin'): ?>

<div class="page-hero">
    <div>
        <div class="page-hero-title">Admin Tools</div>
        <div class="page-hero-sub">Statistics, exports, and bulk operations</div>
    </div>
</div>

<!-- Stats -->
<div class="admin-section">
    <div class="admin-section-head"><h3>Applicant Statistics</h3></div>
    <div class="admin-section-body">
        <?php $total = array_sum($app_status_counts); ?>
        <div class="stat-mini-grid">
            <div class="stat-mini"><div class="stat-mini-num"><?= $total ?></div><div class="stat-mini-label">Total</div></div>
            <div class="stat-mini"><div class="stat-mini-num"><?= $app_status_counts['new_applicant'] ?? 0 ?></div><div class="stat-mini-label">New</div></div>
            <div class="stat-mini"><div class="stat-mini-num"><?= $app_status_counts['under_review'] ?? 0 ?></div><div class="stat-mini-label">Under Review</div></div>
            <div class="stat-mini"><div class="stat-mini-num"><?= $app_status_counts['archived'] ?? 0 ?></div><div class="stat-mini-label">Archived</div></div>
            <div class="stat-mini" style="border-color:var(--indigo-200,#c7d2fe);">
                <div class="stat-mini-num" style="color:var(--indigo-600,#4338ca);"><?= $counts['hired'] ?? 0 ?></div>
                <div class="stat-mini-label">Hired</div>
            </div>
        </div>
    </div>
</div>

<!-- Export -->
<div class="admin-section">
    <div class="admin-section-head"><h3>Export Applicant Data</h3></div>
    <div class="admin-section-body">
        <form method="POST" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
            <input type="hidden" name="action" value="export_csv">
            <div class="fg" style="margin:0;">
                <label>Filter by Status</label>
                <select name="export_status" style="width:200px;">
                    <option value="">All Applicants</option>
                    <option value="new_applicant">New Applicant</option>
                    <option value="under_review">Under Review</option>
                    <option value="archived">Archived</option>
                </select>
            </div>
            <button type="submit" class="btn-lg btn-success-lg">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                Export CSV
            </button>
        </form>
    </div>
</div>

<!-- Archive old -->
<div class="admin-section" style="border-color:#fed7aa;">
    <div class="admin-section-head" style="background:#fff8f1;border-bottom-color:#fed7aa;"><h3>Archive Old Applications</h3></div>
    <div class="admin-section-body">
        <p style="font-size:13px;color:var(--gray-500);margin-bottom:16px;">Automatically archive applications older than a specified number of days that are not in an active stage.</p>
        <form method="POST" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;" onsubmit="return confirm('Archive old applications?')">
            <input type="hidden" name="action" value="archive_old">
            <div class="fg" style="margin:0;">
                <label>Days old (minimum)</label>
                <input type="number" name="days_old" value="180" min="30" style="width:110px;">
            </div>
            <button type="submit" class="btn-lg btn-warning-lg">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg>
                Archive Now
            </button>
        </form>
    </div>
</div>


<?php /* ════════════════════════════════════════════
       VIEW: HR DASHBOARD (default)
       ════════════════════════════════════════════ */
else: ?>

<div class="page-hero">
    <div>
        <div class="page-hero-title">Applicant Management</div>
        <div class="page-hero-sub">Score and evaluate applicants. Offer letters are generated automatically after a passed background check.</div>
    </div>
    <div class="hero-actions">
        <form method="POST" style="margin:0;">
            <input type="hidden" name="action" value="pull_from_recruitment">
            <button type="submit" class="pull-btn">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.5"/></svg>
                Pull from Recruitment
            </button>
        </form>
    </div>
</div>

<!-- Status summary pills -->
<?php
$pillMap = [
    'new_applicant'=>['label'=>'New','cls'=>'sp-new_applicant'],
    'under_review' =>['label'=>'Under Review','cls'=>'sp-under_review'],
    'pending'      =>['label'=>'Pending','cls'=>'sp-pending'],
    'shortlisted'  =>['label'=>'Shortlisted','cls'=>'sp-shortlisted'],
    'for_hiring'   =>['label'=>'For Hiring','cls'=>'sp-for_hiring'],
    'offer_sent'   =>['label'=>'Offer Sent','cls'=>'sp-offer_sent'],
    'hired'        =>['label'=>'Hired','cls'=>'sp-hired'],
    'rejected'     =>['label'=>'Rejected','cls'=>'sp-rejected'],
    'archived'     =>['label'=>'Archived','cls'=>'sp-archived'],
];
?>
<div class="status-pills">
    <?php foreach ($pillMap as $k => $p): if (!isset($counts[$k]) || $counts[$k] == 0) continue; ?>
        <span class="status-pill <?= $p['cls'] ?>">
            <?= $p['label'] ?>
            <span class="pill-count"><?= $counts[$k] ?></span>
        </span>
    <?php endforeach; ?>
</div>

<!-- Filter toolbar -->
<form method="GET" class="filter-toolbar">
    <input type="hidden" name="view" value="dashboard">
    <div class="filter-field search-field">
        <label>Search</label>
        <input type="text" name="search" placeholder="Name, email, app no…" value="<?= htmlspecialchars($search) ?>">
    </div>
    <div class="filter-field" style="flex:0 1 175px;">
        <label>Position</label>
        <select name="filter_position">
            <option value="">All Positions</option>
            <?php foreach ($pos_options as $po): ?>
                <option value="<?= htmlspecialchars($po['position_applied']) ?>" <?= $filter_position===$po['position_applied']?'selected':'' ?>>
                    <?= htmlspecialchars($po['position_applied']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filter-field" style="flex:0 1 160px;">
        <label>Status</label>
        <select name="filter_app_status">
            <option value="">All Statuses</option>
            <option value="new_applicant" <?= $filter_app_status==='new_applicant'?'selected':'' ?>>New Applicant</option>
            <option value="under_review"  <?= $filter_app_status==='under_review' ?'selected':'' ?>>Under Review</option>
            <option value="archived"      <?= $filter_app_status==='archived'     ?'selected':'' ?>>Archived</option>
        </select>
    </div>
    <div class="filter-field" style="flex:0 1 140px;">
        <label>Date From</label>
        <input type="date" name="date_from" value="<?= htmlspecialchars($filter_date_from) ?>">
    </div>
    <div class="filter-field" style="flex:0 1 140px;">
        <label>Date To</label>
        <input type="date" name="date_to" value="<?= htmlspecialchars($filter_date_to) ?>">
    </div>
    <div class="filter-actions">
        <button type="submit" class="btn-lg btn-primary-lg">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            Filter
        </button>
        <a href="applicants.php?view=dashboard" class="btn-lg btn-ghost-lg">Clear</a>
    </div>
</form>

<!-- Applicant Table -->
<div class="data-table-wrap">
    <div class="data-table-head">
        <div class="data-table-title">
            All Applicants
            <span class="count-chip"><?= count($applicants) ?></span>
        </div>
    </div>
    <div style="overflow-x:auto;">
        <table class="dtable">
            <thead>
                <tr>
                    <th>#</th>
                    <th>App No.</th>
                    <th>Applicant</th>
                    <th>Position</th>
                    <th>Applied</th>
                    <th>App Status</th>
                    <th>Screening</th>
                    <th>Interview</th>
                    <th>Pipeline</th>
                    <th>Offer</th>
                    <th>CV</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php $rank = 1; foreach ($applicants as $app):
                    $aName = trim($app['full_name'] ?: ($app['first_name'].' '.$app['last_name']));
                    $aInit = initials($aName);
                ?>
                <tr>
                    <td class="rank-cell"><?= $rank++ ?><?= $app['medal'] ?></td>
                    <td class="app-no-cell"><?= htmlspecialchars($app['applicant_no'] ?? '') ?></td>
                    <td>
                        <div class="name-block" style="display:flex;align-items:center;gap:9px;">
                            <div style="width:30px;height:30px;border-radius:50%;background:linear-gradient(135deg,var(--indigo-500,#6366f1),var(--violet-400,#a78bfa));display:grid;place-items:center;font-size:11px;font-weight:800;color:#fff;flex-shrink:0;"><?= $aInit ?></div>
                            <div>
                                <a href="applicants.php?view=profile&id=<?= $app['id'] ?>"><?= htmlspecialchars($aName) ?></a>
                                <span style="display:block;font-size:11.5px;color:var(--gray-400);"><?= htmlspecialchars($app['email']) ?></span>
                            </div>
                        </div>
                    </td>
                    <td style="font-size:12.5px;"><?= htmlspecialchars($app['position_applied']) ?></td>
                    <td style="font-size:12px;color:var(--gray-400);"><?= htmlspecialchars($app['application_date'] ?? '') ?></td>
                    <td><span class="sbadge <?= sbadgeClass($app['application_status'] ?: 'new_applicant') ?>"><?= ucfirst(str_replace('_',' ',$app['application_status'] ?: 'new_applicant')) ?></span></td>
                    <td>
                        <?php if ($app['screening_score'] !== null): ?>
                            <div class="score-wrap">
                                <span class="score-num"><?= $app['screening_score'] ?>%</span>
                                <div class="score-track"><div class="score-fill" style="width:<?= $app['screening_score'] ?>%"></div></div>
                            </div>
                        <?php else: ?><span style="font-size:12px;color:var(--gray-300);">—</span><?php endif; ?>
                    </td>
                    <td style="font-size:13px;"><?= $app['interview_score'] ? '<strong>'.$app['interview_score'].'</strong>/10' : '<span style="color:var(--gray-300);">—</span>' ?></td>
                    <td><span class="sbadge <?= sbadgeClass($app['status']) ?>"><?= ucfirst(str_replace('_',' ',$app['status'])) ?></span></td>
                    <td style="font-size:12px;color:var(--gray-500);">
                        <?php if ($app['offer_sent_at']): ?>
                            <span style="color:var(--teal-500,#14b8a6);font-weight:600;">Sent<?= $app['signed_at'] ? ' & Signed ✓' : '' ?></span>
                        <?php else: ?><span style="color:var(--gray-300);">—</span><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($app['resume_file']): ?>
                            <a href="<?= $base_path ?>uploads/applicants/<?= urlencode($app['resume_file']) ?>" target="_blank" class="act-btn act-success act-btn-sm">
                                <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                CV
                            </a>
                        <?php else: ?><span style="color:var(--gray-300);font-size:12px;">None</span><?php endif; ?>
                    </td>
                    <td>
                        <div class="btn-row">
                            <a href="applicants.php?view=profile&id=<?= $app['id'] ?>" class="act-btn act-ghost act-btn-sm">View</a>
                            <?php if ($app['screening_score'] === null && !$app['transferred_to_recruitment']): ?>
                                <!-- awaiting transfer -->
                            <?php elseif ($app['screening_score'] === null): ?>
                               
                            <?php elseif (!$app['interview_date'] && $app['status']==='shortlisted'): ?>
                                <button class="act-btn act-warning act-btn-sm" onclick="openApplicantModal('interviewModal',<?= $app['id'] ?>)">Schedule</button>
                            <?php elseif ($app['interview_date'] && !$app['interview_score'] && strtotime($app['interview_date'])<=time()): ?>

                                
                            <?php elseif ($app['status']==='offer_sent' || ($app['offer_sent_at'] && !$app['signed_at'])): ?>
                                <button class="act-btn act-primary act-btn-sm" onclick="openApplicantModal('offerModal',<?= $app['id'] ?>)">Offer</button>
                            <?php else: ?>
                                <span style="font-size:11px;color:var(--gray-300);">Done</span>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$applicants): ?>
                <tr>
                    <td colspan="12" style="text-align:center;padding:40px 24px;">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:block;margin:0 auto 10px;opacity:.25;"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/></svg>
                        <span style="color:var(--gray-400);font-size:14px;">No applicants found. Adjust your filters or submit a new application.</span>
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php endif; /* end view switch */ ?>


<!-- ════════════════════════════════════════════
     MODALS — All logic preserved exactly
     ════════════════════════════════════════════ -->

<!-- Score Modal -->
<div id="scoreModal" class="modal">
    <div class="modal-content modal-box">
        <div class="modal-head">
            <h3>Score Applicant</h3>
            <button class="modal-close" onclick="closeModal('scoreModal')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="action" value="score_applicant">
                <input type="hidden" name="applicant_id" id="scoreApplicantId">
                <div class="fg">
                    <label>Screening Score (0–100%)</label>
                    <input type="number" name="screening_score" min="0" max="100" required placeholder="e.g. 85">
                </div>
                <div class="fg">
                    <label>Ranking Notes</label>
                    <textarea name="ranking_notes" placeholder="Justification for this score..." rows="3"></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-lg btn-ghost-lg" onclick="closeModal('scoreModal')">Cancel</button>
                <button type="submit" class="btn-lg btn-primary-lg">Save Score</button>
            </div>
        </form>
    </div>
</div>

<!-- Interview Modal -->
<div id="interviewModal" class="modal">
    <div class="modal-content modal-box">
        <div class="modal-head">
            <h3>Schedule Interview</h3>
            <button class="modal-close" onclick="closeModal('interviewModal')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="action" value="schedule_interview">
                <input type="hidden" name="applicant_id" id="interviewApplicantId">
                <div class="fg">
                    <label>Interview Date & Time</label>
                    <input type="datetime-local" name="interview_date" required>
                </div>
                <div class="fg">
                    <label>Interviewer</label>
                    <select name="interviewer_id" required>
                        <option value="">Select Interviewer</option>
                        <?php foreach ($interviewer_list as $interviewer): ?>
                            <option value="<?= $interviewer['id'] ?>"><?= htmlspecialchars($interviewer['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fg">
                    <label>Notes</label>
                    <textarea name="notes" placeholder="Interview details, venue, etc." rows="3"></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-lg btn-ghost-lg" onclick="closeModal('interviewModal')">Cancel</button>
                <button type="submit" class="btn-lg btn-warning-lg">Schedule Interview</button>
            </div>
        </form>
    </div>
</div>

<!-- Evaluate Modal -->
<div id="evaluateModal" class="modal">
    <div class="modal-content modal-box">
        <div class="modal-head">
            <h3>Evaluate Interview</h3>
            <button class="modal-close" onclick="closeModal('evaluateModal')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="action" value="evaluate_interview">
                <input type="hidden" name="applicant_id" id="evaluateApplicantId">
                <div class="fg-row">
                    <div class="fg">
                        <label>Attitude (0–10)</label>
                        <input type="number" name="interview_attitude" min="0" max="10" step="0.1" required>
                    </div>
                    <div class="fg">
                        <label>Technical Skills (0–10)</label>
                        <input type="number" name="interview_skills" min="0" max="10" step="0.1" required>
                    </div>
                </div>
                <div class="fg">
                    <label>Communication (0–10)</label>
                    <input type="number" name="interview_comm" min="0" max="10" step="0.1" required>
                </div>
                <div class="fg">
                    <label>Evaluation Notes</label>
                    <textarea name="interview_notes" placeholder="Detailed feedback..." rows="3"></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-lg btn-ghost-lg" onclick="closeModal('evaluateModal')">Cancel</button>
                <button type="submit" class="btn-lg btn-success-lg">Save Evaluation</button>
            </div>
        </form>
    </div>
</div>

<!-- Background Check Modal -->
<div id="bgCheckModal" class="modal">
    <div class="modal-content modal-box">
        <div class="modal-head">
            <h3>Background Check</h3>
            <button class="modal-close" onclick="closeModal('bgCheckModal')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="action" value="background_check">
                <input type="hidden" name="applicant_id" id="bgCheckApplicantId">
                <div class="fg">
                    <label>Background Check Result</label>
                    <select name="bg_check_status" required>
                        <option value="passed">✅ Passed</option>
                        <option value="failed">❌ Failed</option>
                    </select>
                </div>
                <div class="fg">
                    <label>Notes</label>
                    <textarea name="bg_check_notes" placeholder="Details of background check..." rows="3"></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-lg btn-ghost-lg" onclick="closeModal('bgCheckModal')">Cancel</button>
                <button type="submit" class="btn-lg btn-danger-lg">Update Status</button>
            </div>
        </form>
    </div>
</div>

<!-- Offer Letter Modal -->
<div id="offerModal" class="modal">
    <div class="modal-content modal-box">
        <div class="modal-head">
            <h3>Offer Letter</h3>
            <button class="modal-close" onclick="closeModal('offerModal')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="action" value="sign_offer">
                <input type="hidden" name="applicant_id" id="offerApplicantId">
                <div class="fg">
                    <label>Offer Details</label>
                    <textarea id="offerContent" readonly rows="6" style="background:var(--gray-50,#f8fafc);font-size:13px;"></textarea>
                </div>
                <div class="fg-check fg">
                    <label><input type="checkbox" name="accept_offer" required> I accept and sign this offer</label>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-lg btn-ghost-lg" onclick="closeModal('offerModal')">Cancel</button>
                <button type="submit" class="btn-lg btn-success-lg">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                    Sign & Hire
                </button>
            </div>
        </form>
    </div>
</div>

<script>
// ── Modal helpers ─────────────────────────────────────────────────────────────
// ── MODAL SYSTEM ─────────────────────────────────────────────────────────────
function openApplicantModal(modalId, applicantId) {
    const modal = document.getElementById(modalId);
    if (!modal) return;

    // Set the hidden input for applicant_id
    const idField = modalId.replace('Modal', 'ApplicantId');
    const el = document.getElementById(idField);
    if (el) el.value = applicantId;

    // Show modal using both class and inline style (belt + suspenders)
    modal.classList.add('open');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';

    // Fetch offer letter content if needed
    if (modalId === 'offerModal') {
        fetch('get_offer.php?id=' + applicantId)
            .then(r => r.text())
            .then(txt => {
                const oc = document.getElementById('offerContent');
                if (oc) oc.value = txt;
            });
    }
}

function openModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('open');
    el.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}

function closeModal(id) {
    const el = id ? document.getElementById(id) : null;
    if (el) {
        el.classList.remove('open');
        el.style.display = 'none';
    } else {
        // Close all open modals
        document.querySelectorAll('.modal.open, .modal[style*="flex"]').forEach(m => {
            m.classList.remove('open');
            m.style.display = 'none';
        });
    }
    document.body.style.overflow = '';
}

// Close on backdrop click (clicking the dark overlay area, not the modal box)
document.addEventListener('click', function(e) {
    if (e.target.classList.contains('modal')) {
        e.target.classList.remove('open');
        e.target.style.display = 'none';
        document.body.style.overflow = '';
    }
});

// Close on Escape
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeModal(null);
    }
});

// Job position edit modal helper (unchanged)
function openEditPosition(id, title, dept, desc, active) {
    document.getElementById('posModalTitle').textContent = 'Edit Job Position';
    document.getElementById('positionId').value  = id;
    document.getElementById('posTitle').value    = title;
    document.getElementById('posDept').value     = dept;
    document.getElementById('posDesc').value     = desc;
    document.getElementById('posActive').checked = active == 1;
    openModal('addPositionModal');
}
</script>

<?php require_once '../includes/footer.php'; ?>