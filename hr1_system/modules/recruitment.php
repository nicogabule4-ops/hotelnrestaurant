<?php
require_once '../includes/db.php';
$page_title = 'Recruitment Management';
$base_path = '../';
$db = getDB();

// ─── AUTO-MIGRATE: existing sync fields ──────────────────────────────────────
$db->query("ALTER TABLE job_vacancies ADD COLUMN IF NOT EXISTS company_name VARCHAR(150) NOT NULL DEFAULT ''");
$db->query("ALTER TABLE job_vacancies ADD COLUMN IF NOT EXISTS location VARCHAR(150) NOT NULL DEFAULT ''");

// ─── AUTO-MIGRATE: new recruitment module tables ──────────────────────────────
$db->query("CREATE TABLE IF NOT EXISTS recruitment_candidates (
    candidate_id      INT AUTO_INCREMENT PRIMARY KEY,
    applicant_id      INT NOT NULL,
    position_applied  VARCHAR(150),
    recruitment_stage ENUM('imported','screening','interview_scheduled','interview_done','final_review','offer','hired','rejected','talent_pool') DEFAULT 'imported',
    recruiter_id      INT DEFAULT NULL,
    status_updated_date DATETIME DEFAULT NOW(),
    created_at        DATETIME DEFAULT NOW(),
    UNIQUE KEY uq_applicant (applicant_id)
)");

$db->query("CREATE TABLE IF NOT EXISTS interview_schedule (
    interview_id   INT AUTO_INCREMENT PRIMARY KEY,
    candidate_id   INT NOT NULL,
    interview_date DATE NOT NULL,
    interview_time TIME NOT NULL,
    interviewer    VARCHAR(150),
    interview_type ENUM('online','onsite') DEFAULT 'onsite',
    meeting_link   VARCHAR(255),
    location       VARCHAR(255),
    notes          TEXT,
    status         ENUM('scheduled','completed','cancelled','rescheduled') DEFAULT 'scheduled',
    created_at     DATETIME DEFAULT NOW(),
    FOREIGN KEY (candidate_id) REFERENCES recruitment_candidates(candidate_id) ON DELETE CASCADE
)");

$db->query("CREATE TABLE IF NOT EXISTS interview_evaluations (
    evaluation_id       INT AUTO_INCREMENT PRIMARY KEY,
    candidate_id        INT NOT NULL,
    interview_id        INT DEFAULT NULL,
    communication       TINYINT DEFAULT 0 COMMENT '1-10',
    technical_knowledge TINYINT DEFAULT 0 COMMENT '1-10',
    problem_solving     TINYINT DEFAULT 0 COMMENT '1-10',
    cultural_fit        TINYINT DEFAULT 0 COMMENT '1-10',
    overall_rating      DECIMAL(4,2) DEFAULT 0,
    feedback            TEXT,
    evaluated_by        VARCHAR(150),
    evaluated_at        DATETIME DEFAULT NOW(),
    FOREIGN KEY (candidate_id) REFERENCES recruitment_candidates(candidate_id) ON DELETE CASCADE
)");

$db->query("CREATE TABLE IF NOT EXISTS recruitment_notes (
    note_id      INT AUTO_INCREMENT PRIMARY KEY,
    candidate_id INT NOT NULL,
    note_text    TEXT NOT NULL,
    created_by   VARCHAR(150),
    created_at   DATETIME DEFAULT NOW(),
    FOREIGN KEY (candidate_id) REFERENCES recruitment_candidates(candidate_id) ON DELETE CASCADE
)");

$db->query("CREATE TABLE IF NOT EXISTS recruitment_status_history (
    history_id   INT AUTO_INCREMENT PRIMARY KEY,
    candidate_id INT NOT NULL,
    stage_from   VARCHAR(80),
    stage_to     VARCHAR(80),
    changed_by   VARCHAR(150),
    changed_at   DATETIME DEFAULT NOW(),
    remarks      TEXT,
    FOREIGN KEY (candidate_id) REFERENCES recruitment_candidates(candidate_id) ON DELETE CASCADE
)");

$msg = '';

// ─── UTILITY: sync vacancy → jobs table ──────────────────────────────────────
function syncVacancyToJobs($db, $vacancyId) {
    $vacancyId = (int)$vacancyId;
    $q = "SELECT v.*, d.dept_name FROM job_vacancies v LEFT JOIN departments d ON v.department_id=d.id WHERE v.id=$vacancyId";
    $v = $db->query($q)->fetch_assoc();
    if (!$v) return;
    $job_no          = $v['vacancy_no'];
    $company         = $v['company_name'] ?? 'Your Company';
    $location        = $v['location'] ?? 'TBD';
    $category        = $v['dept_name'] ?? '';
    $employment      = $v['employment_type'];
    $salary          = $v['salary_range'];
    $description     = $v['job_description'];
    $responsibilities = $v['requirements'];
    $qualifications  = $v['requirements'];
    $deadline        = $v['closing_date'];
    $posted_by       = $v['requested_by'] ?: $v['approved_by'] ?: 'NULL';
    $posted_date     = $v['posting_date'] ?: date('Y-m-d H:i:s');
    $status_map      = 'draft';
    if ($v['status'] === 'published')                        $status_map = 'published';
    elseif (in_array($v['status'], ['closed','cancelled']))  $status_map = 'closed';
    $esc = function($val) use ($db) { return "'" . $db->real_escape_string($val) . "'"; };
    $res = $db->query("SELECT id FROM jobs WHERE job_no=" . $esc($job_no));
    if ($res && $res->num_rows) {
        $db->query("UPDATE jobs SET
            title="          . $esc($v['job_title'])   . ",
            company_name="   . $esc($company)           . ",
            location="       . $esc($location)          . ",
            category="       . $esc($category)          . ",
            employment_type=" . $esc($employment)       . ",
            salary_range="   . $esc($salary)            . ",
            description="    . $esc($description)       . ",
            responsibilities=" . $esc($responsibilities) . ",
            qualifications=" . $esc($qualifications)    . ",
            application_deadline=" . $esc($deadline)    . ",
            posted_by="      . ($posted_by === 'NULL' ? 'NULL' : intval($posted_by)) . ",
            posted_date="    . $esc($posted_date)       . ",
            status="         . $esc($status_map)        . "
            WHERE job_no="   . $esc($job_no));
    } else {
        $db->query("INSERT INTO jobs (
            job_no,title,company_name,location,category,employment_type,salary_range,
            description,responsibilities,qualifications,application_deadline,posted_by,posted_date,status
        ) VALUES (
            " . $esc($job_no)          . "," . $esc($v['job_title']) . "," . $esc($company)    . ",
            " . $esc($location)        . "," . $esc($category)       . "," . $esc($employment) . ",
            " . $esc($salary)          . "," . $esc($description)    . "," . $esc($responsibilities) . ",
            " . $esc($qualifications)  . "," . $esc($deadline)       . ",
            " . ($posted_by === 'NULL' ? 'NULL' : intval($posted_by)) . ",
            " . $esc($posted_date)     . "," . $esc($status_map)     . "
        )");
    }
}

// ─── HELPER: log stage change ─────────────────────────────────────────────────
function logStageChange($db, $candidate_id, $from, $to, $by = 'HR', $remarks = '') {
    $candidate_id = (int)$candidate_id;
    $from    = $db->real_escape_string($from);
    $to      = $db->real_escape_string($to);
    $by      = $db->real_escape_string($by);
    $remarks = $db->real_escape_string($remarks);
    $db->query("INSERT INTO recruitment_status_history (candidate_id,stage_from,stage_to,changed_by,remarks)
                VALUES ($candidate_id,'$from','$to','$by','$remarks')");
}

// ─── POST HANDLERS ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── EXISTING: add vacancy ────────────────────────────────────────────────
    if ($action === 'add') {
        $no   = generateNo('VAC', 'job_vacancies', 'vacancy_no');
        $stmt = $db->prepare("INSERT INTO job_vacancies (vacancy_no,job_title,company_name,location,department_id,positions_available,job_description,requirements,salary_range,employment_type,posting_date,closing_date,status,requested_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $uid  = $_SESSION['user_id'];
        $stmt->bind_param('sssssisssssisi',
            $no, $_POST['job_title'], $_POST['company_name'], $_POST['location'], $_POST['department_id'], $_POST['positions_available'],
            $_POST['job_description'], $_POST['requirements'], $_POST['salary_range'],
            $_POST['employment_type'], $_POST['posting_date'], $_POST['closing_date'], $_POST['status'], $uid);
        $stmt->execute();
        $syncId = $db->insert_id;
        syncVacancyToJobs($db, $syncId);
        $msg = 'success:Job vacancy added!';
    }

    // ── EXISTING: edit vacancy ───────────────────────────────────────────────
    if ($action === 'edit') {
        $id   = (int)$_POST['id'];
        $stmt = $db->prepare("UPDATE job_vacancies SET job_title=?,company_name=?,location=?,department_id=?,positions_available=?,job_description=?,requirements=?,salary_range=?,employment_type=?,posting_date=?,closing_date=?,status=? WHERE id=?");
        $stmt->bind_param('sssiisssssssi',
            $_POST['job_title'], $_POST['company_name'], $_POST['location'], $_POST['department_id'], $_POST['positions_available'],
            $_POST['job_description'], $_POST['requirements'], $_POST['salary_range'],
            $_POST['employment_type'], $_POST['posting_date'], $_POST['closing_date'], $_POST['status'], $id);
        $stmt->execute();
        syncVacancyToJobs($db, $id);
        $msg = 'success:Vacancy updated!';
    }

    // ── EXISTING: approve vacancy ────────────────────────────────────────────
    if ($action === 'approve') {
        $id  = (int)$_POST['id'];
        $uid = $_SESSION['user_id'];
        $db->query("UPDATE job_vacancies SET status='approved', approved_by=$uid WHERE id=$id");
        syncVacancyToJobs($db, $id);
        $msg = 'success:Vacancy approved!';
    }

    // ── NEW: import applicant into recruitment pipeline ──────────────────────
    if ($action === 'import_applicant') {
        $applicant_id    = (int)$_POST['applicant_id'];
        $position        = $db->real_escape_string(trim($_POST['position_applied'] ?? ''));
        $recruiter_id    = (int)($_POST['recruiter_id'] ?? 0) ?: 'NULL';

        // avoid duplicate imports
        $chk = $db->query("SELECT candidate_id FROM recruitment_candidates WHERE applicant_id=$applicant_id LIMIT 1");
        if ($chk && $chk->num_rows > 0) {
            $msg = 'error:Applicant is already in the recruitment pipeline.';
        } else {
            $rid_sql = ($recruiter_id === 'NULL') ? 'NULL' : $recruiter_id;
            $db->query("INSERT INTO recruitment_candidates (applicant_id, position_applied, recruitment_stage, recruiter_id)
                        VALUES ($applicant_id, '$position', 'imported', $rid_sql)");
            $new_cid = $db->insert_id;
            logStageChange($db, $new_cid, '', 'imported', 'System', 'Imported from Applicant Management');
            // mark applicant as transferred
            $db->query("UPDATE applicants SET transferred_to_recruitment=1, transferred_at=NOW(), status='pending' WHERE id=$applicant_id");
            $msg = 'success:Applicant imported into recruitment pipeline.';
        }
    }

    // ── NEW: move candidate to a new stage ───────────────────────────────────
    if ($action === 'move_stage') {
        $candidate_id = (int)$_POST['candidate_id'];
        $new_stage    = $db->real_escape_string($_POST['new_stage'] ?? '');
        $changed_by   = $db->real_escape_string(trim($_POST['changed_by'] ?? 'HR'));
        $remarks      = $db->real_escape_string(trim($_POST['remarks'] ?? ''));

        $cur = $db->query("SELECT recruitment_stage FROM recruitment_candidates WHERE candidate_id=$candidate_id LIMIT 1");
        $old_stage = $cur ? ($cur->fetch_assoc()['recruitment_stage'] ?? '') : '';

        $db->query("UPDATE recruitment_candidates SET recruitment_stage='$new_stage', status_updated_date=NOW() WHERE candidate_id=$candidate_id");
        logStageChange($db, $candidate_id, $old_stage, $new_stage, $changed_by, $remarks);

        // if hired → mark applicant as hired and push to onboarding
        if ($new_stage === 'hired') {
            $ar = $db->query("SELECT applicant_id FROM recruitment_candidates WHERE candidate_id=$candidate_id LIMIT 1");
            if ($ar) {
                $aid = (int)$ar->fetch_assoc()['applicant_id'];
                $db->query("UPDATE applicants SET status='hired', signed_at=NOW() WHERE id=$aid");
            }
        }
        $msg = 'success:Stage updated to ' . ucfirst(str_replace('_', ' ', $new_stage)) . '.';
    }

    // ── NEW: screen candidate (approve/reject/request info) ──────────────────
    if ($action === 'screen_candidate') {
        $candidate_id    = (int)$_POST['candidate_id'];
        $screen_decision = $db->real_escape_string($_POST['screen_decision'] ?? 'approved');
        $screen_note     = $db->real_escape_string(trim($_POST['screen_note'] ?? ''));
        $screened_by     = $db->real_escape_string(trim($_POST['screened_by'] ?? 'HR'));

        $stage_map = [
            'approved'         => 'interview_scheduled',
            'rejected'         => 'rejected',
            'request_info'     => 'screening',
        ];
        $new_stage = $stage_map[$screen_decision] ?? 'screening';

        $cur = $db->query("SELECT recruitment_stage FROM recruitment_candidates WHERE candidate_id=$candidate_id LIMIT 1");
        $old_stage = $cur ? ($cur->fetch_assoc()['recruitment_stage'] ?? '') : '';

        $db->query("UPDATE recruitment_candidates SET recruitment_stage='$new_stage', status_updated_date=NOW() WHERE candidate_id=$candidate_id");
        logStageChange($db, $candidate_id, $old_stage, $new_stage, $screened_by, $screen_note);

        // save note
        if ($screen_note) {
            $db->query("INSERT INTO recruitment_notes (candidate_id, note_text, created_by)
                        VALUES ($candidate_id, '$screen_note', '$screened_by')");
        }
        $msg = 'success:Screening decision saved.';
    }

    // ── NEW: schedule interview ───────────────────────────────────────────────
    if ($action === 'schedule_interview') {
        $candidate_id    = (int)$_POST['candidate_id'];
        $interview_date  = $db->real_escape_string($_POST['interview_date'] ?? '');
        $interview_time  = $db->real_escape_string($_POST['interview_time'] ?? '');
        $interviewer     = $db->real_escape_string(trim($_POST['interviewer'] ?? ''));
        $interview_type  = $db->real_escape_string($_POST['interview_type'] ?? 'onsite');
        $meeting_link    = $db->real_escape_string(trim($_POST['meeting_link'] ?? ''));
        $loc             = $db->real_escape_string(trim($_POST['location'] ?? ''));
        $notes           = $db->real_escape_string(trim($_POST['notes'] ?? ''));

        $db->query("INSERT INTO interview_schedule
            (candidate_id, interview_date, interview_time, interviewer, interview_type, meeting_link, location, notes)
            VALUES ($candidate_id, '$interview_date', '$interview_time', '$interviewer', '$interview_type', '$meeting_link', '$loc', '$notes')");

        $cur = $db->query("SELECT recruitment_stage FROM recruitment_candidates WHERE candidate_id=$candidate_id LIMIT 1");
        $old_stage = $cur ? ($cur->fetch_assoc()['recruitment_stage'] ?? '') : '';
        $db->query("UPDATE recruitment_candidates SET recruitment_stage='interview_scheduled', status_updated_date=NOW() WHERE candidate_id=$candidate_id");
        logStageChange($db, $candidate_id, $old_stage, 'interview_scheduled', $interviewer, 'Interview scheduled for ' . $interview_date);
        $msg = 'success:Interview scheduled successfully.';
    }

    // ── NEW: submit interview evaluation ─────────────────────────────────────
    if ($action === 'submit_evaluation') {
        $candidate_id   = (int)$_POST['candidate_id'];
        $interview_id   = (int)($_POST['interview_id'] ?? 0) ?: 'NULL';
        $comm           = min(10, max(1, (int)($_POST['communication']       ?? 0)));
        $tech           = min(10, max(1, (int)($_POST['technical_knowledge'] ?? 0)));
        $prob           = min(10, max(1, (int)($_POST['problem_solving']     ?? 0)));
        $cult           = min(10, max(1, (int)($_POST['cultural_fit']        ?? 0)));
        $overall        = round(($comm + $tech + $prob + $cult) / 4, 2);
        $feedback       = $db->real_escape_string(trim($_POST['feedback']     ?? ''));
        $evaluated_by   = $db->real_escape_string(trim($_POST['evaluated_by'] ?? 'HR'));
        $iid_sql        = ($interview_id === 'NULL') ? 'NULL' : $interview_id;

        $db->query("INSERT INTO interview_evaluations
            (candidate_id, interview_id, communication, technical_knowledge, problem_solving, cultural_fit, overall_rating, feedback, evaluated_by)
            VALUES ($candidate_id, $iid_sql, $comm, $tech, $prob, $cult, $overall, '$feedback', '$evaluated_by')");

        // mark interview as completed
        if ($interview_id !== 'NULL') {
            $db->query("UPDATE interview_schedule SET status='completed' WHERE interview_id=$interview_id");
        }

        $cur = $db->query("SELECT recruitment_stage FROM recruitment_candidates WHERE candidate_id=$candidate_id LIMIT 1");
        $old_stage = $cur ? ($cur->fetch_assoc()['recruitment_stage'] ?? '') : '';
        $db->query("UPDATE recruitment_candidates SET recruitment_stage='interview_done', status_updated_date=NOW() WHERE candidate_id=$candidate_id");
        logStageChange($db, $candidate_id, $old_stage, 'interview_done', $evaluated_by, "Overall score: $overall/10");
        $msg = 'success:Evaluation submitted. Overall score: ' . $overall . '/10';
    }

    // ── NEW: final hiring decision ────────────────────────────────────────────
    if ($action === 'hiring_decision') {
        $candidate_id = (int)$_POST['candidate_id'];
        $decision     = $db->real_escape_string($_POST['decision'] ?? 'rejected');
        $decided_by   = $db->real_escape_string(trim($_POST['decided_by'] ?? 'HR'));
        $remarks      = $db->real_escape_string(trim($_POST['remarks'] ?? ''));

        $stage_map = [
            'hired'       => 'hired',
            'rejected'    => 'rejected',
            'talent_pool' => 'talent_pool',
        ];
        $new_stage = $stage_map[$decision] ?? 'rejected';

        $cur = $db->query("SELECT rc.recruitment_stage, rc.applicant_id FROM recruitment_candidates rc WHERE candidate_id=$candidate_id LIMIT 1");
        $row = $cur ? $cur->fetch_assoc() : [];
        $old_stage = $row['recruitment_stage'] ?? '';
        $applicant_id = (int)($row['applicant_id'] ?? 0);

        $db->query("UPDATE recruitment_candidates SET recruitment_stage='$new_stage', status_updated_date=NOW() WHERE candidate_id=$candidate_id");
        logStageChange($db, $candidate_id, $old_stage, $new_stage, $decided_by, $remarks);

        if ($new_stage === 'hired' && $applicant_id) {
            $db->query("UPDATE applicants SET status='hired', signed_at=NOW() WHERE id=$applicant_id");
            // generate offer letter entry in applicants
            $ar = $db->query("SELECT position_applied FROM applicants WHERE id=$applicant_id LIMIT 1");
            $posName = $ar ? ($db->real_escape_string($ar->fetch_assoc()['position_applied'] ?? 'the role')) : 'the role';
            $offer = "Dear Candidate,\n\nWe are pleased to offer you the position of $posName at our company.\nPlease report to HR for onboarding details.";
            $offer_esc = $db->real_escape_string($offer);
            $db->query("UPDATE applicants SET offer_letter='$offer_esc', offer_sent_at=NOW(), status='offer_sent' WHERE id=$applicant_id AND status!='hired'");
        }
        if ($new_stage === 'rejected' && $applicant_id) {
            $db->query("UPDATE applicants SET status='rejected' WHERE id=$applicant_id");
        }
        $msg = 'success:Decision recorded — ' . ucfirst(str_replace('_', ' ', $new_stage)) . '.';
    }

    // ── NEW: add recruitment note ─────────────────────────────────────────────
    if ($action === 'add_rec_note') {
        $candidate_id = (int)$_POST['candidate_id'];
        $note_text    = $db->real_escape_string(trim($_POST['note_text'] ?? ''));
        $created_by   = $db->real_escape_string(trim($_POST['created_by'] ?? 'HR'));
        if ($note_text) {
            $db->query("INSERT INTO recruitment_notes (candidate_id, note_text, created_by) VALUES ($candidate_id, '$note_text', '$created_by')");
        }
        $msg = 'success:Note added.';
    }
}

// ─── GET HANDLERS (existing) ──────────────────────────────────────────────────
if (isset($_GET['delete'])) {
    $id  = (int)$_GET['delete'];
    $row = $db->query("SELECT vacancy_no FROM job_vacancies WHERE id=$id")->fetch_assoc();
    if ($row) {
        $db->query("DELETE FROM jobs WHERE job_no='" . $db->real_escape_string($row['vacancy_no']) . "'");
    }
    $db->query("DELETE FROM job_vacancies WHERE id=$id");
    $msg = 'success:Vacancy deleted.';
}
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id      = (int)$_GET['id'];
    $action  = $_GET['action'];
    $allowed = ['draft','pending_approval','approved','published','closed','cancelled'];
    if (in_array($action, $allowed)) {
        $db->query("UPDATE job_vacancies SET status='$action' WHERE id=$id");
        syncVacancyToJobs($db, $id);
        $msg = 'success:Status updated.';
    }
}

// ─── DATA QUERIES ─────────────────────────────────────────────────────────────
$search = $_GET['search'] ?? '';
$where  = '1=1';
if ($search) $where .= " AND (v.job_title LIKE '%$search%' OR v.vacancy_no LIKE '%$search%' OR v.company_name LIKE '%$search%' OR v.location LIKE '%$search%')";

$vacancies = $db->query("SELECT v.*, d.dept_name, u.full_name as req_by_name, j.id AS job_id, j.status AS portal_status
    FROM job_vacancies v
    LEFT JOIN departments d ON v.department_id=d.id
    LEFT JOIN users u ON v.requested_by=u.id
    LEFT JOIN jobs j ON j.job_no = v.vacancy_no
    WHERE $where ORDER BY v.created_at DESC");
$vrows = [];
while ($r = $vacancies->fetch_assoc()) $vrows[] = $r;

$depts = [];
$dr = $db->query("SELECT * FROM departments ORDER BY dept_name");
while ($d = $dr->fetch_assoc()) $depts[] = $d;

// predefined options (existing)
$job_titles        = ['Head Chef','Receptionist','Server','Bartender','Manager'];
$companies         = ['Acme Corp','Globex','Initech','Umbrella'];
$locations         = ['Manila','Quezon City','Cebu','Davao'];
$salary_ranges     = ['₱18,000 - ₱25,000','₱25,000 - ₱35,000','₱35,000+'];
$requirements_list = ['High School Diploma','Bachelor\'s Degree','5+ years experience','Fluent English'];
$title_to_dept_name = ['Head Chef'=>'Kitchen','Server'=>'Dining','Bartender'=>'Bar','Receptionist'=>'Front Office','Manager'=>'Administration'];
$title_dept_map = [];
foreach ($depts as $d) {
    foreach ($title_to_dept_name as $jt => $dn) {
        if (strcasecmp($d['dept_name'], $dn) === 0) $title_dept_map[$jt] = $d['id'];
    }
}

$counts = [];
$cr = $db->query("SELECT status, COUNT(*) as c FROM job_vacancies GROUP BY status");
while ($r = $cr->fetch_assoc()) $counts[$r['status']] = $r['c'];

// ── Pipeline data ────────────────────────────────────────────────────────────
$pipeline_filter = $_GET['pipeline_stage'] ?? '';
$pipeline_where  = $pipeline_filter ? "AND rc.recruitment_stage='$pipeline_filter'" : '';

$pipeline_rows = $db->query("
    SELECT rc.*,
           a.full_name, a.first_name, a.last_name, a.email, a.phone,
           a.position_applied as app_position,
           doc.resume_file,
           u.full_name as recruiter_name,
           ev.overall_rating, ev.communication, ev.technical_knowledge, ev.problem_solving, ev.cultural_fit, ev.feedback,
           is2.interview_date, is2.interview_time, is2.interviewer, is2.interview_type, is2.meeting_link, is2.location as int_location, is2.status as int_status, is2.interview_id
    FROM recruitment_candidates rc
    LEFT JOIN applicants a ON a.id = rc.applicant_id
    LEFT JOIN applicant_documents doc ON doc.applicant_id = a.id
    LEFT JOIN users u ON u.id = rc.recruiter_id
    LEFT JOIN (SELECT candidate_id, MAX(evaluation_id) as last_eval FROM interview_evaluations GROUP BY candidate_id) latest_ev ON latest_ev.candidate_id = rc.candidate_id
    LEFT JOIN interview_evaluations ev ON ev.evaluation_id = latest_ev.last_eval
    LEFT JOIN (SELECT candidate_id, MAX(interview_id) as last_int FROM interview_schedule GROUP BY candidate_id) latest_is ON latest_is.candidate_id = rc.candidate_id
    LEFT JOIN interview_schedule is2 ON is2.interview_id = latest_is.last_int
    WHERE 1=1 $pipeline_where
    ORDER BY rc.status_updated_date DESC
") ?: null;
$pipeline = $pipeline_rows ? $pipeline_rows->fetch_all(MYSQLI_ASSOC) : [];

// Pipeline stage counts
$stage_counts = [];
$scr = $db->query("SELECT recruitment_stage, COUNT(*) as c FROM recruitment_candidates GROUP BY recruitment_stage");
if ($scr) while ($r = $scr->fetch_assoc()) $stage_counts[$r['recruitment_stage']] = $r['c'];

// Upcoming interviews (next 14 days)
$upcoming = $db->query("
    SELECT isc.*, rc.candidate_id, rc.position_applied,
           a.full_name, a.first_name, a.last_name
    FROM interview_schedule isc
    JOIN recruitment_candidates rc ON rc.candidate_id = isc.candidate_id
    JOIN applicants a ON a.id = rc.applicant_id
    WHERE isc.interview_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY)
      AND isc.status = 'scheduled'
    ORDER BY isc.interview_date ASC, isc.interview_time ASC
    LIMIT 10
") ?: null;
$upcoming_interviews = $upcoming ? $upcoming->fetch_all(MYSQLI_ASSOC) : [];

// Applicants available for import (transferred but not yet in pipeline)
$importable = $db->query("
    SELECT a.id, a.full_name, a.first_name, a.last_name, a.email, a.position_applied, a.application_date
    FROM applicants a
    WHERE a.transferred_to_recruitment = 1
      AND a.id NOT IN (SELECT applicant_id FROM recruitment_candidates)
    ORDER BY a.application_date DESC
") ?: null;
$importable_applicants = $importable ? $importable->fetch_all(MYSQLI_ASSOC) : [];

// Recruiters/HR users
$recruiters_res = $db->query("SELECT id, full_name FROM users WHERE role IN ('hr_manager','supervisor','recruiter') ORDER BY full_name");
$recruiters = $recruiters_res ? $recruiters_res->fetch_all(MYSQLI_ASSOC) : [];

// Active tab
$active_tab = $_GET['tab'] ?? 'vacancies';

function vBadge($s) {
    $m = ['draft'=>'badge-gray','pending_approval'=>'badge-yellow','approved'=>'badge-blue','published'=>'badge-green','closed'=>'badge-red','cancelled'=>'badge-red'];
    return $m[$s] ?? 'badge-gray';
}
function stageBadgeClass($s) {
    $m = [
        'imported'             => 'badge-gray',
        'screening'            => 'badge-yellow',
        'interview_scheduled'  => 'badge-blue',
        'interview_done'       => 'badge-blue',
        'final_review'         => 'badge-yellow',
        'offer'                => 'badge-green',
        'hired'                => 'badge-green',
        'rejected'             => 'badge-red',
        'talent_pool'          => 'badge-gray',
    ];
    return $m[$s] ?? 'badge-gray';
}

require_once '../includes/header.php';
if ($msg) { [$t,$txt] = explode(':',$msg,2); echo "<script>document.addEventListener('DOMContentLoaded',()=>showToast('".addslashes($txt)."','$t'));</script>"; }
?>

<!-- ── Tab navigation ─────────────────────────────────────────────────────── -->
<div style="display:flex;gap:4px;margin-bottom:20px;border-bottom:2px solid var(--gray-200);padding-bottom:0;">
    <?php
    $tabs = [
        'vacancies'  => 'Job Vacancies',
        'pipeline'   => 'Recruitment Pipeline',
        'import'     => 'Import Applicants' . (count($importable_applicants) ? ' <span class="badge badge-yellow" style="font-size:11px;padding:1px 7px;">' . count($importable_applicants) . '</span>' : ''),
        'interviews' => 'Interviews',
        
    ];
    foreach ($tabs as $key => $label): ?>
        <a href="?tab=<?= $key ?>" style="padding:10px 18px;font-size:14px;font-weight:500;text-decoration:none;border-bottom:2px solid transparent;margin-bottom:-2px;
            <?= $active_tab === $key ? 'color:var(--blue-600,#2563eb);border-bottom-color:var(--blue-600,#2563eb);' : 'color:var(--gray-500);' ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>


<?php /* ══════════════════════════════════════════════════════════════════════
       TAB: JOB VACANCIES (original content, unchanged)
   ══════════════════════════════════════════════════════════════════════ */
if ($active_tab === 'vacancies'): ?>

<div class="filter-bar">
    <div style="flex:1 1 100%;margin-bottom:10px;font-size:13px;color:var(--gray-600);">
        Changes here are automatically synced to the public job portal (see Job Listings).
    </div>
    <div class="search-wrap">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="text" placeholder="Search job title, vacancy ID..." class="table-search" data-target="#vacancyTable" value="<?= e($search) ?>">
    </div>
    <button class="btn btn-primary" onclick="toggleAddForm()">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
        Post New Vacancy
    </button>
</div>

<!-- inline add form -->
<div id="addVacancySection" class="card" style="display:none;margin-bottom:20px;">
    <div class="card-header"><span class="card-title">Post New Job Vacancy</span></div>
    <div class="card-body">
        <form method="POST" id="inlineAddForm">
            <input type="hidden" name="action" value="add">
            <div class="form-grid">
                <div class="form-group"><label>Job Title *</label>
                    <select name="job_title" required><option value="">Select...</option><?php foreach ($job_titles as $jt): ?><option value="<?= e($jt) ?>"><?= e($jt) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group"><label>Company Name *</label>
                    <select name="company_name" required><option value="">Select...</option><?php foreach ($companies as $c): ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group"><label>Location *</label>
                    <select name="location" required><option value="">Select...</option><?php foreach ($locations as $loc): ?><option value="<?= e($loc) ?>"><?= e($loc) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group"><label>Department *</label>
                    <select name="department_id" required><option value="">Select...</option><?php foreach ($depts as $d): ?><option value="<?= $d['id'] ?>"><?= e($d['dept_name']) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group"><label>Positions Available *</label><input type="number" name="positions_available" min="1" value="1" required></div>
                <div class="form-group"><label>Employment Type</label>
                    <select name="employment_type"><option value="full_time">Full Time</option><option value="part_time">Part Time</option><option value="contractual">Contractual</option><option value="seasonal">Seasonal</option></select>
                </div>
                <div class="form-group"><label>Salary Range</label>
                    <select name="salary_range"><option value="">Select...</option><?php foreach($salary_ranges as $sr): ?><option value="<?= e($sr) ?>"><?= e($sr) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group"><label>Posting Date</label><input type="date" name="posting_date" value="<?= date('Y-m-d') ?>"></div>
                <div class="form-group"><label>Closing Date</label><input type="date" name="closing_date"></div>
                <div class="form-group"><label>Status</label>
                    <select name="status"><option value="draft">Draft</option><option value="pending_approval">Pending Approval</option><option value="approved">Approved</option><option value="published">Published</option><option value="closed">Closed</option><option value="cancelled">Cancelled</option></select>
                </div>
                <div class="form-group full"><label>Job Description</label><textarea name="job_description" rows="3"></textarea></div>
                <div class="form-group full"><label>Requirements</label>
                    <select name="requirements"><option value="">Select...</option><?php foreach($requirements_list as $req): ?><option value="<?= e($req) ?>"><?= e($req) ?></option><?php endforeach; ?></select>
                </div>
            </div>
            <div class="mt-2"><button type="submit" class="btn btn-primary">Add Vacancy</button> <button type="button" class="btn btn-outline" onclick="toggleAddForm()">Cancel</button></div>
        </form>
    </div>
</div>

<!-- Status Summary -->
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px;">
    <?php $labels = ['published'=>'Ready to Post','approved'=>'Approved','pending_approval'=>'Pending Approval','draft'=>'Draft','closed'=>'Closed','cancelled'=>'Cancelled'];
    foreach ($labels as $k=>$l): ?>
    <span class="badge <?= vBadge($k) ?>" style="font-size:13px;padding:6px 14px;"><?= $l ?>: <?= $counts[$k] ?? 0 ?></span>
    <?php endforeach; ?>
</div>

<!-- Vacancies Table -->
<div class="card">
    <div class="card-header">
        <span class="card-title">Job Vacancies</span>
        <button onclick="printSection('vacancyTable')" class="btn btn-outline btn-sm">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="15" height="15"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
            Print
        </button>
    </div>
    <div class="table-wrapper">
        <table id="vacancyTable">
            <thead>
                <tr><th>Vacancy No.</th><th>Job Title</th><th>Company</th><th>Location</th><th>Portal</th><th>Dept.</th><th>Type</th><th>Positions</th><th>Closing Date</th><th>Status</th><th>Actions</th></tr>
            </thead>
            <tbody>
                <?php if (empty($vrows)): ?>
                <tr><td colspan="11"><div class="empty-state"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg><h3>No vacancies found</h3><p>Post a new vacancy above.</p></div></td></tr>
                <?php else: foreach ($vrows as $v): ?>
                <tr>
                    <td><span class="fw-600 text-blue"><?= e($v['vacancy_no']) ?></span></td>
                    <td><span class="fw-600"><?= e($v['job_title']) ?></span><br><small class="text-muted"><?= e($v['req_by_name'] ?? '—') ?></small></td>
                    <td><?= e($v['company_name'] ?? '—') ?></td>
                    <td><?= e($v['location'] ?? '—') ?></td>
                    <td><?= $v['portal_status'] ? '<span title="'.$v['portal_status'].'">' . ($v['portal_status']==='published' ? '&#x2705;' : '&#x1F6A7;') . '</span>' : '&ndash;' ?></td>
                    <td><?= e($v['dept_name'] ?? '—') ?></td>
                    <td><?= ucfirst(str_replace('_',' ',$v['employment_type'])) ?></td>
                    <td style="text-align:center;font-weight:700;color:var(--blue-700)"><?= $v['positions_available'] ?></td>
                    <td><?= $v['closing_date'] ? date('M d, Y', strtotime($v['closing_date'])) : '—' ?></td>
                    <td><span class="badge <?= vBadge($v['status']) ?>"><?= $labels[$v['status']] ?? ucfirst(str_replace('_',' ',$v['status'])) ?></span></td>
                    <td>
                        <div class="btn-group">
                            <button class="btn btn-outline btn-sm" onclick='openEditVacancy(<?= json_encode($v) ?>)'>Edit</button>
                            <?php if ($v['status'] === 'pending_approval'): ?>
                            <form method="POST" style="display:inline"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= $v['id'] ?>"><button type="submit" class="btn btn-success btn-sm">Approve</button></form>
                            <?php endif; ?>
                            <?php if (!in_array($v['status'], ['published','closed','cancelled'])): ?>
                            <a href="?action=published&id=<?= $v['id'] ?>" class="btn btn-primary btn-sm">Ready to Post</a>
                            <?php endif; ?>
                            <?php if ($v['status'] === 'published'): ?>
                            <a href="?action=closed&id=<?= $v['id'] ?>" class="btn btn-warning btn-sm">Close</a>
                            <?php endif; ?>
                            <button class="btn btn-danger btn-sm" onclick="confirmDelete('?delete=<?= $v['id'] ?>')">Del</button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Process Flow -->



<?php /* ══════════════════════════════════════════════════════════════════════
       TAB: IMPORT APPLICANTS
   ══════════════════════════════════════════════════════════════════════ */
elseif ($active_tab === 'import'): ?>

<div class="card">
    <div class="card-header"><span class="card-title">Applicants Ready for Import</span></div>
    <div class="table-wrapper">
        <table>
            <thead>
                <tr><th>Name</th><th>Email</th><th>Position Applied</th><th>Date Applied</th><th>Action</th></tr>
            </thead>
            <tbody>
                <?php if (empty($importable_applicants)): ?>
                <tr><td colspan="5"><div class="empty-state"><h3>No applicants to import</h3><p>Applicants must be transferred from the Applicant Management module first.</p></div></td></tr>
                <?php else: foreach ($importable_applicants as $ia): ?>
                <tr>
                    <td class="fw-600"><?= e($ia['full_name'] ?: ($ia['first_name'].' '.$ia['last_name'])) ?></td>
                    <td><?= e($ia['email']) ?></td>
                    <td><?= e($ia['position_applied']) ?></td>
                    <td><?= e($ia['application_date']) ?></td>
                    <td>
                        <button class="btn btn-primary btn-sm" onclick="openImportModal(<?= $ia['id'] ?>, '<?= addslashes($ia['full_name'] ?: ($ia['first_name'].' '.$ia['last_name'])) ?>', '<?= addslashes($ia['position_applied']) ?>')">
                            Import to Pipeline
                        </button>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>


<?php /* ══════════════════════════════════════════════════════════════════════
       TAB: RECRUITMENT PIPELINE
   ══════════════════════════════════════════════════════════════════════ */
elseif ($active_tab === 'pipeline'): ?>

<!-- Stage filter pills -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px;">
    <?php
    $stage_labels = [
        '' => 'All',
        'imported' => 'Imported', 'screening' => 'Screening',
        'interview_scheduled' => 'Interview Scheduled', 'interview_done' => 'Evaluated',
        'final_review' => 'Final Review', 'offer' => 'Offer Sent',
        'hired' => 'Hired', 'rejected' => 'Rejected', 'talent_pool' => 'Talent Pool',
    ];
    foreach ($stage_labels as $sk => $sl): ?>
        <a href="?tab=pipeline&pipeline_stage=<?= urlencode($sk) ?>"
           class="badge <?= ($pipeline_filter === $sk) ? 'badge-blue' : 'badge-gray' ?>"
           style="font-size:13px;padding:6px 14px;text-decoration:none;">
            <?= $sl ?><?= isset($stage_counts[$sk]) ? ' ('.$stage_counts[$sk].')' : (($sk==='' && array_sum($stage_counts)) ? ' ('.array_sum($stage_counts).')' : '') ?>
        </a>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="card-header"><span class="card-title">Recruitment Pipeline</span></div>
    <div class="table-wrapper">
        <table>
            <thead>
                <tr><th>Candidate</th><th>Position</th><th>Stage</th><th>Last Interview</th><th>Score</th><th>Recruiter</th><th>Updated</th><th>Actions</th></tr>
            </thead>
            <tbody>
                <?php if (empty($pipeline)): ?>
                <tr><td colspan="8"><div class="empty-state"><h3>No candidates in pipeline</h3><p>Import applicants from the Import tab above.</p></div></td></tr>
                <?php else: foreach ($pipeline as $p): ?>
                <tr>
                    <td>
                        <span class="fw-600"><?= e($p['full_name'] ?: ($p['first_name'].' '.$p['last_name'])) ?></span><br>
                        <small class="text-muted"><?= e($p['email']) ?></small>
                    </td>
                    <td><?= e($p['position_applied'] ?: $p['app_position']) ?></td>
                    <td><span class="badge <?= stageBadgeClass($p['recruitment_stage']) ?>"><?= ucfirst(str_replace('_',' ',$p['recruitment_stage'])) ?></span></td>
                    <td>
                        <?php if ($p['interview_date']): ?>
                            <?= date('M d, Y', strtotime($p['interview_date'])) ?> <?= date('h:i A', strtotime($p['interview_time'])) ?><br>
                            <small class="text-muted"><?= ucfirst($p['interview_type']) ?> — <?= e($p['interviewer']) ?></small>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td>
                        <?php if ($p['overall_rating']): ?>
                            <span class="fw-600" style="color:var(--blue-600)"><?= number_format($p['overall_rating'],1) ?>/10</span>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td><?= e($p['recruiter_name'] ?? '—') ?></td>
                    <td style="font-size:12px;color:var(--gray-500)"><?= date('M d', strtotime($p['status_updated_date'])) ?></td>
                    <td>
                        <div class="btn-group">
                            <button class="btn btn-outline btn-sm" onclick="openCandidateDetail(<?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)">View</button>
                            <?php if (in_array($p['recruitment_stage'], ['imported','screening'])): ?>
                                <button class="btn btn-warning btn-sm" onclick="openScreenModal(<?= $p['candidate_id'] ?>)">Screen</button>
                            <?php endif; ?>
                            <?php if ($p['recruitment_stage'] === 'interview_scheduled'): ?>
                                <button class="btn btn-success btn-sm" onclick="openEvalModal(<?= $p['candidate_id'] ?>, <?= $p['interview_id'] ?: 0 ?>)">Evaluate</button>
                            <?php endif; ?>
                            <?php if (in_array($p['recruitment_stage'], ['interview_done','final_review'])): ?>
                                <button class="btn btn-primary btn-sm" onclick="openDecisionModal(<?= $p['candidate_id'] ?>)">Decide</button>
                            <?php endif; ?>
                            <?php if (in_array($p['recruitment_stage'], ['imported','screening','interview_scheduled'])): ?>
                                <button class="btn btn-outline btn-sm" onclick="openScheduleModal(<?= $p['candidate_id'] ?>)">Schedule</button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>


<?php /* ══════════════════════════════════════════════════════════════════════
       TAB: INTERVIEWS
   ══════════════════════════════════════════════════════════════════════ */
elseif ($active_tab === 'interviews'): ?>

<div class="card">
    <div class="card-header"><span class="card-title">Upcoming Interviews (Next 14 Days)</span></div>
    <div class="table-wrapper">
        <table>
            <thead>
                <tr><th>Candidate</th><th>Position</th><th>Date & Time</th><th>Interviewer</th><th>Type</th><th>Location / Link</th><th>Status</th></tr>
            </thead>
            <tbody>
                <?php if (empty($upcoming_interviews)): ?>
                <tr><td colspan="7"><div class="empty-state"><h3>No upcoming interviews</h3><p>Schedule interviews from the Pipeline tab.</p></div></td></tr>
                <?php else: foreach ($upcoming_interviews as $ui): ?>
                <tr>
                    <td class="fw-600"><?= e($ui['full_name'] ?: ($ui['first_name'].' '.$ui['last_name'])) ?></td>
                    <td><?= e($ui['position_applied']) ?></td>
                    <td><?= date('M d, Y', strtotime($ui['interview_date'])) ?> <?= date('h:i A', strtotime($ui['interview_time'])) ?></td>
                    <td><?= e($ui['interviewer']) ?></td>
                    <td><?= ucfirst($ui['interview_type']) ?></td>
                    <td><?= e($ui['meeting_link'] ?: $ui['location'] ?: '—') ?></td>
                    <td><span class="badge <?= $ui['status']==='scheduled'?'badge-blue':'badge-gray' ?>"><?= ucfirst($ui['status']) ?></span></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- All interviews -->
<?php
$all_interviews = $db->query("
    SELECT isc.*, rc.position_applied, a.full_name, a.first_name, a.last_name
    FROM interview_schedule isc
    JOIN recruitment_candidates rc ON rc.candidate_id=isc.candidate_id
    JOIN applicants a ON a.id=rc.applicant_id
    ORDER BY isc.interview_date DESC, isc.interview_time DESC
");
$all_int = $all_interviews ? $all_interviews->fetch_all(MYSQLI_ASSOC) : [];
?>
<div class="card">
    <div class="card-header"><span class="card-title">All Interview Records</span></div>
    <div class="table-wrapper">
        <table>
            <thead>
                <tr><th>Candidate</th><th>Position</th><th>Date & Time</th><th>Interviewer</th><th>Type</th><th>Notes</th><th>Status</th></tr>
            </thead>
            <tbody>
                <?php if (empty($all_int)): ?>
                <tr><td colspan="7"><div class="empty-state"><h3>No interviews recorded yet.</h3></div></td></tr>
                <?php else: foreach ($all_int as $ai): ?>
                <tr>
                    <td class="fw-600"><?= e($ai['full_name'] ?: ($ai['first_name'].' '.$ai['last_name'])) ?></td>
                    <td><?= e($ai['position_applied']) ?></td>
                    <td><?= date('M d, Y', strtotime($ai['interview_date'])) ?> <?= date('h:i A', strtotime($ai['interview_time'])) ?></td>
                    <td><?= e($ai['interviewer']) ?></td>
                    <td><?= ucfirst($ai['interview_type']) ?></td>
                    <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= e($ai['notes'] ?? '—') ?></td>
                    <td><span class="badge <?= ['scheduled'=>'badge-blue','completed'=>'badge-green','cancelled'=>'badge-red','rescheduled'=>'badge-yellow'][$ai['status']] ?? 'badge-gray' ?>"><?= ucfirst($ai['status']) ?></span></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>


<?php /* ══════════════════════════════════════════════════════════════════════
       TAB: RECRUITMENT DASHBOARD
   ══════════════════════════════════════════════════════════════════════ */
elseif ($active_tab === 'dashboard'): ?>

<?php
// Stats
$total_candidates = array_sum($stage_counts);
$active_in_pipeline = ($stage_counts['imported'] ?? 0) + ($stage_counts['screening'] ?? 0)
    + ($stage_counts['interview_scheduled'] ?? 0) + ($stage_counts['interview_done'] ?? 0)
    + ($stage_counts['final_review'] ?? 0) + ($stage_counts['offer'] ?? 0);
$total_hired    = $stage_counts['hired']    ?? 0;
$total_rejected = $stage_counts['rejected'] ?? 0;
?>

<!-- Stat cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:14px;margin-bottom:24px;">
    <?php $stats = [
        ['Total Candidates',  $total_candidates,     'var(--blue-600)'],
        ['Active in Pipeline',$active_in_pipeline,   'var(--yellow-600,#ca8a04)'],
        ['Interviews Upcoming',count($upcoming_interviews),'var(--blue-400,#60a5fa)'],
        ['Hired',             $total_hired,           'var(--green-600,#16a34a)'],
        ['Rejected',          $total_rejected,        'var(--red-500,#ef4444)'],
        ['Talent Pool',       $stage_counts['talent_pool'] ?? 0,'var(--gray-500)'],
    ]; foreach ($stats as [$lbl,$val,$clr]): ?>
    <div style="background:#f8fafc;border:1px solid var(--gray-200);border-radius:10px;padding:18px;text-align:center;">
        <div style="font-size:28px;font-weight:700;color:<?= $clr ?>"><?= $val ?></div>
        <div style="font-size:12px;color:var(--gray-500);margin-top:4px;"><?= $lbl ?></div>
    </div>
    <?php endforeach; ?>
</div>

<!-- Pipeline stage breakdown -->


<!-- Upcoming interviews on dashboard -->
<div class="card">
    <div class="card-header"><span class="card-title">Upcoming Interviews</span><a href="?tab=interviews" class="btn btn-outline btn-sm">View All</a></div>
    <div class="table-wrapper">
        <table>
            <thead><tr><th>Candidate</th><th>Date</th><th>Time</th><th>Interviewer</th><th>Type</th></tr></thead>
            <tbody>
                <?php if (empty($upcoming_interviews)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--gray-400);padding:16px;">No upcoming interviews.</td></tr>
                <?php else: foreach ($upcoming_interviews as $ui): ?>
                <tr>
                    <td><?= e($ui['full_name'] ?: ($ui['first_name'].' '.$ui['last_name'])) ?></td>
                    <td><?= date('M d, Y', strtotime($ui['interview_date'])) ?></td>
                    <td><?= date('h:i A', strtotime($ui['interview_time'])) ?></td>
                    <td><?= e($ui['interviewer']) ?></td>
                    <td><?= ucfirst($ui['interview_type']) ?></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php endif; /* end tab switch */ ?>


<!-- ═══════════════════════════════════════════════════════════════════════════
     EXISTING MODALS (unchanged)
 ═══════════════════════════════════════════════════════════════════════════ -->

<!-- ADD VACANCY MODAL -->
<div class="modal" id="addVacancyModal">
    <div class="modal-header"><span class="modal-title">Post New Job Vacancy</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="add">
    <div class="modal-body">
        <div class="form-grid">
            <div class="form-group"><label>Job Title *</label><select name="job_title" required><option value="">Select...</option><?php foreach ($job_titles as $jt): ?><option value="<?= e($jt) ?>"><?= e($jt) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Company Name *</label><select name="company_name" required><option value="">Select...</option><?php foreach ($companies as $c): ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Location *</label><select name="location" required><option value="">Select...</option><?php foreach ($locations as $loc): ?><option value="<?= e($loc) ?>"><?= e($loc) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Department *</label><select name="department_id" required><option value="">Select...</option><?php foreach ($depts as $d): ?><option value="<?= $d['id'] ?>"><?= e($d['dept_name']) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Positions Available *</label><input type="number" name="positions_available" min="1" value="1" required></div>
            <div class="form-group"><label>Employment Type</label><select name="employment_type"><option value="full_time">Full Time</option><option value="part_time">Part Time</option><option value="contractual">Contractual</option><option value="seasonal">Seasonal</option></select></div>
            <div class="form-group"><label>Salary Range</label><select name="salary_range"><option value="">Select...</option><?php foreach($salary_ranges as $sr): ?><option value="<?= e($sr) ?>"><?= e($sr) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Posting Date</label><input type="date" name="posting_date" value="<?= date('Y-m-d') ?>"></div>
            <div class="form-group"><label>Closing Date</label><input type="date" name="closing_date"></div>
            <div class="form-group"><label>Status</label><select name="status"><option value="draft">Draft</option><option value="pending_approval">Pending Approval</option><option value="approved">Approved</option><option value="published">Ready to Post</option><option value="closed">Closed</option><option value="cancelled">Cancelled</option></select></div>
            <div class="form-group full"><label>Job Description</label><textarea name="job_description" rows="3"></textarea></div>
            <div class="form-group full"><label>Requirements</label><select name="requirements"><option value="">Select...</option><?php foreach($requirements_list as $req): ?><option value="<?= e($req) ?>"><?= e($req) ?></option><?php endforeach; ?></select></div>
        </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Add Vacancy</button></div>
    </form>
</div>

<!-- EDIT VACANCY MODAL -->
<div class="modal" id="editVacancyModal">
    <div class="modal-header"><span class="modal-title">Edit Vacancy</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="edit">
    <input type="hidden" name="id" id="ev_id">
    <div class="modal-body">
        <div class="form-grid">
            <div class="form-group"><label>Job Title *</label><select name="job_title" id="ev_title" required><option value="">Select...</option><?php foreach ($job_titles as $jt): ?><option value="<?= e($jt) ?>"><?= e($jt) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Company Name *</label><select name="company_name" id="ev_company" required><option value="">Select...</option><?php foreach ($companies as $c): ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Location *</label><select name="location" id="ev_location" required><option value="">Select...</option><?php foreach ($locations as $loc): ?><option value="<?= e($loc) ?>"><?= e($loc) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Department</label><select name="department_id" id="ev_dept"><option value="">Select...</option><?php foreach ($depts as $d): ?><option value="<?= $d['id'] ?>"><?= e($d['dept_name']) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Positions</label><input type="number" name="positions_available" id="ev_pos" min="1"></div>
            <div class="form-group"><label>Employment Type</label><select name="employment_type" id="ev_type"><option value="full_time">Full Time</option><option value="part_time">Part Time</option><option value="contractual">Contractual</option><option value="seasonal">Seasonal</option></select></div>
            <div class="form-group"><label>Salary Range</label><select name="salary_range" id="ev_sal"><option value="">Select...</option><?php foreach($salary_ranges as $sr): ?><option value="<?= e($sr) ?>"><?= e($sr) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Posting Date</label><input type="date" name="posting_date" id="ev_post"></div>
            <div class="form-group"><label>Closing Date</label><input type="date" name="closing_date" id="ev_close"></div>
            <div class="form-group"><label>Status</label><select name="status" id="ev_status"><option value="draft">Draft</option><option value="pending_approval">Pending Approval</option><option value="approved">Approved</option><option value="published">Ready to Post</option><option value="closed">Closed</option><option value="cancelled">Cancelled</option></select></div>
            <div class="form-group full"><label>Job Description</label><textarea name="job_description" id="ev_desc" rows="3"></textarea></div>
            <div class="form-group full"><label>Requirements</label><select name="requirements" id="ev_req"><option value="">Select...</option><?php foreach($requirements_list as $req): ?><option value="<?= e($req) ?>"><?= e($req) ?></option><?php endforeach; ?></select></div>
        </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Update Vacancy</button></div>
    </form>
</div>


<!-- ═══════════════════════════════════════════════════════════════════════════
     NEW MODALS
 ═══════════════════════════════════════════════════════════════════════════ -->

<!-- IMPORT APPLICANT MODAL -->
<div class="modal" id="importModal">
    <div class="modal-header"><span class="modal-title">Import Applicant to Pipeline</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="import_applicant">
    <input type="hidden" name="applicant_id" id="imp_applicant_id">
    <div class="modal-body">
        <p style="margin-bottom:14px;">Importing: <strong id="imp_name"></strong></p>
        <div class="form-group"><label>Position Applied</label><input type="text" name="position_applied" id="imp_position"></div>
        <div class="form-group"><label>Assign Recruiter</label>
            <select name="recruiter_id"><option value="">— Unassigned —</option>
            <?php foreach ($recruiters as $rec): ?><option value="<?= $rec['id'] ?>"><?= e($rec['full_name']) ?></option><?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Import</button></div>
    </form>
</div>

<!-- SCREEN CANDIDATE MODAL -->
<div class="modal" id="screenModal">
    <div class="modal-header"><span class="modal-title">Screen Candidate</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="screen_candidate">
    <input type="hidden" name="candidate_id" id="scr_candidate_id">
    <div class="modal-body">
        <div class="form-group"><label>Screening Decision *</label>
            <select name="screen_decision" required>
                <option value="approved">Approve for Interview</option>
                <option value="rejected">Reject Candidate</option>
                <option value="request_info">Request Additional Information</option>
            </select>
        </div>
        <div class="form-group"><label>Notes / Comments</label><textarea name="screen_note" rows="4" placeholder="Write evaluation notes…"></textarea></div>
        <div class="form-group"><label>Screened By</label><input type="text" name="screened_by" placeholder="Your name" required></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Save Decision</button></div>
    </form>
</div>

<!-- SCHEDULE INTERVIEW MODAL -->
<div class="modal" id="scheduleModal">
    <div class="modal-header"><span class="modal-title">Schedule Interview</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="schedule_interview">
    <input type="hidden" name="candidate_id" id="sched_candidate_id">
    <div class="modal-body">
        <div class="form-grid">
            <div class="form-group"><label>Interview Date *</label><input type="date" name="interview_date" required></div>
            <div class="form-group"><label>Interview Time *</label><input type="time" name="interview_time" required></div>
            <div class="form-group"><label>Interviewer *</label><input type="text" name="interviewer" placeholder="Full name" required></div>
            <div class="form-group"><label>Interview Type</label>
                <select name="interview_type">
                    <option value="onsite">Onsite</option>
                    <option value="online">Online</option>
                </select>
            </div>
            <div class="form-group"><label>Meeting Link (if online)</label><input type="text" name="meeting_link" placeholder="https://meet.google.com/..."></div>
            <div class="form-group"><label>Location (if onsite)</label><input type="text" name="location" placeholder="Room / address"></div>
        </div>
        <div class="form-group"><label>Notes</label><textarea name="notes" rows="3" placeholder="Preparation instructions, agenda…"></textarea></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Schedule Interview</button></div>
    </form>
</div>

<!-- INTERVIEW EVALUATION MODAL -->
<div class="modal" id="evalModal">
    <div class="modal-header"><span class="modal-title">Interview Evaluation</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="submit_evaluation">
    <input type="hidden" name="candidate_id" id="eval_candidate_id">
    <input type="hidden" name="interview_id"  id="eval_interview_id">
    <div class="modal-body">
        <p style="font-size:13px;color:var(--gray-500);margin-bottom:14px;">Rate each criterion from 1 (lowest) to 10 (highest).</p>
        <div class="form-grid">
            <div class="form-group"><label>Communication Skills (1–10)</label><input type="number" name="communication" min="1" max="10" required></div>
            <div class="form-group"><label>Technical Knowledge (1–10)</label><input type="number" name="technical_knowledge" min="1" max="10" required></div>
            <div class="form-group"><label>Problem Solving (1–10)</label><input type="number" name="problem_solving" min="1" max="10" required></div>
            <div class="form-group"><label>Cultural Fit (1–10)</label><input type="number" name="cultural_fit" min="1" max="10" required></div>
        </div>
        <div class="form-group"><label>Written Feedback</label><textarea name="feedback" rows="4" placeholder="Detailed evaluation comments…"></textarea></div>
        <div class="form-group"><label>Evaluated By</label><input type="text" name="evaluated_by" placeholder="Your name" required></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Submit Evaluation</button></div>
    </form>
</div>

<!-- HIRING DECISION MODAL -->
<div class="modal" id="decisionModal">
    <div class="modal-header"><span class="modal-title">Final Hiring Decision</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <form method="POST">
    <input type="hidden" name="action" value="hiring_decision">
    <input type="hidden" name="candidate_id" id="dec_candidate_id">
    <div class="modal-body">
        <div class="form-group"><label>Decision *</label>
            <select name="decision" required>
                <option value="hired">Hire Candidate</option>
                <option value="rejected">Reject Candidate</option>
                <option value="talent_pool">Place in Talent Pool</option>
            </select>
        </div>
        <div class="form-group"><label>Remarks</label><textarea name="remarks" rows="3" placeholder="Reason for decision…"></textarea></div>
        <div class="form-group"><label>Decided By</label><input type="text" name="decided_by" placeholder="Your name" required></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button><button type="submit" class="btn btn-primary">Confirm Decision</button></div>
    </form>
</div>

<!-- CANDIDATE DETAIL MODAL -->
<div class="modal" id="candidateDetailModal" style="max-width:640px;">
    <div class="modal-header"><span class="modal-title">Candidate Detail</span><button class="modal-close" onclick="closeModal()">✕</button></div>
    <div class="modal-body" id="candidateDetailBody" style="font-size:14px;"></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal()">Close</button></div>
</div>

<!-- ── SCRIPTS ──────────────────────────────────────────────────────────── -->
<script>
function toggleAddForm() {
    const sec = document.getElementById('addVacancySection');
    if (!sec) return;
    sec.style.display = sec.style.display === 'none' ? 'block' : 'none';
}

function openEditVacancy(v) {
    const setVal = (id,val)=>{
        const el=document.getElementById(id); if(!el) return;
        if(el.tagName==='SELECT'){
            let found=false;
            for(let opt of el.options){ if(opt.value===val){found=true;break;} }
            if(!found && val){ let opt=document.createElement('option'); opt.value=val; opt.text=val; el.add(opt); }
            el.value=val;
        } else { el.value=val; }
    };
    document.getElementById('ev_id').value=v.id;
    setVal('ev_title',v.job_title||''); setVal('ev_company',v.company_name||''); setVal('ev_location',v.location||'');
    setVal('ev_dept',v.department_id||''); setVal('ev_pos',v.positions_available||1);
    setVal('ev_type',v.employment_type||'full_time'); setVal('ev_sal',v.salary_range||'');
    setVal('ev_close',v.closing_date||''); setVal('ev_status',v.status||'draft');
    setVal('ev_desc',v.job_description||''); setVal('ev_req',v.requirements||'');
    openModal('editVacancyModal');
}

// New modal openers
function openImportModal(id, name, position) {
    document.getElementById('imp_applicant_id').value = id;
    document.getElementById('imp_name').textContent   = name;
    document.getElementById('imp_position').value     = position;
    openModal('importModal');
}
function openScreenModal(candidateId) {
    document.getElementById('scr_candidate_id').value = candidateId;
    openModal('screenModal');
}
function openScheduleModal(candidateId) {
    document.getElementById('sched_candidate_id').value = candidateId;
    openModal('scheduleModal');
}
function openEvalModal(candidateId, interviewId) {
    document.getElementById('eval_candidate_id').value = candidateId;
    document.getElementById('eval_interview_id').value = interviewId;
    openModal('evalModal');
}
function openDecisionModal(candidateId) {
    document.getElementById('dec_candidate_id').value = candidateId;
    openModal('decisionModal');
}
function openCandidateDetail(p) {
    const name  = p.full_name || ((p.first_name||'') + ' ' + (p.last_name||'')).trim();
    const score = p.overall_rating ? parseFloat(p.overall_rating).toFixed(1) : '—';
    const intDate = p.interview_date ? (new Date(p.interview_date+'T'+p.interview_time).toLocaleString()) : '—';
    let html = `
        <table style="width:100%;border-collapse:collapse;font-size:13px;">
            <tr><td style="padding:6px 0;color:var(--gray-500);width:40%">Name</td><td class="fw-600">${name}</td></tr>
            <tr><td style="padding:6px 0;color:var(--gray-500)">Email</td><td>${p.email||'—'}</td></tr>
            <tr><td style="padding:6px 0;color:var(--gray-500)">Phone</td><td>${p.phone||'—'}</td></tr>
            <tr><td style="padding:6px 0;color:var(--gray-500)">Position</td><td>${p.position_applied||p.app_position||'—'}</td></tr>
            <tr><td style="padding:6px 0;color:var(--gray-500)">Stage</td><td>${(p.recruitment_stage||'').replace(/_/g,' ')}</td></tr>
            <tr><td style="padding:6px 0;color:var(--gray-500)">Last Interview</td><td>${intDate}</td></tr>
            <tr><td style="padding:6px 0;color:var(--gray-500)">Interviewer</td><td>${p.interviewer||'—'}</td></tr>
            <tr><td colspan="2" style="padding-top:12px;font-weight:600;">Evaluation</td></tr>
            <tr><td style="padding:4px 0;color:var(--gray-500)">Overall</td><td class="fw-600" style="color:var(--blue-600)">${score}/10</td></tr>
            <tr><td style="padding:4px 0;color:var(--gray-500)">Communication</td><td>${p.communication||'—'}</td></tr>
            <tr><td style="padding:4px 0;color:var(--gray-500)">Technical Knowledge</td><td>${p.technical_knowledge||'—'}</td></tr>
            <tr><td style="padding:4px 0;color:var(--gray-500)">Problem Solving</td><td>${p.problem_solving||'—'}</td></tr>
            <tr><td style="padding:4px 0;color:var(--gray-500)">Cultural Fit</td><td>${p.cultural_fit||'—'}</td></tr>
            <tr><td style="padding:6px 0;color:var(--gray-500)">Feedback</td><td style="white-space:pre-line">${p.feedback||'—'}</td></tr>
        </table>`;
    document.getElementById('candidateDetailBody').innerHTML = html;
    openModal('candidateDetailModal');
}

// Auto-select dept from job title (existing)
const jobTitleDeptMap = <?= json_encode($title_dept_map) ?>;
document.addEventListener('DOMContentLoaded', ()=>{
    const addTitle = document.querySelector('[name=job_title]');
    const addDept  = document.querySelector('[name=department_id]');
    if(addTitle && addDept){
        addTitle.addEventListener('change', e=>{ const d=jobTitleDeptMap[e.target.value]; if(d) addDept.value=d; });
    }
    const editTitle = document.getElementById('ev_title');
    const editDept  = document.getElementById('ev_dept');
    if(editTitle && editDept){
        editTitle.addEventListener('change', e=>{ const d=jobTitleDeptMap[e.target.value]; if(d) editDept.value=d; });
    }
});
</script>

<?php require_once '../includes/footer.php'; ?>