<?php
require_once '../includes/db.php';
if (!isset($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }
$db = getDB();
// table check
function tableExists($db, $name){
    $r = $db->query("SHOW TABLES LIKE '".$db->real_escape_string($name)."'");
    return $r && $r->num_rows>0;
}
if (!tableExists($db,'jobs')) {
    header('Location: setup_jobs.php'); exit;
}
$page_title = 'Create Job';
$current_page = 'hr_jobs';
$base_path = '../';

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title']);
    $company = trim($_POST['company_name']);
    $location = trim($_POST['location']);
    $category = trim($_POST['category']);
    $type = $_POST['employment_type'];
    $salary = trim($_POST['salary_range']);
    $description = trim($_POST['description']);
    $responsibilities = trim($_POST['responsibilities']);
    $qualifications = trim($_POST['qualifications']);
    $deadline = $_POST['application_deadline'];

    if ($title === '') $errors[] = 'Job title required';
    if ($company === '') $errors[] = 'Company name required';
    if ($location === '') $errors[] = 'Location required';

    if (!$errors) {
        // generate job_no
        $job_no = 'JOB-' . date('Y') . '-' . str_pad(rand(1,999),3,'0',STR_PAD_LEFT);
        $stmt = $db->prepare('INSERT INTO jobs (job_no,title,company_name,location,category,employment_type,salary_range,description,responsibilities,qualifications,application_deadline,posted_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('ssssssssssss',$job_no,$title,$company,$location,$category,$type,$salary,$description,$responsibilities,$qualifications,$deadline,$_SESSION['user_id']);
        $stmt->execute();
        header('Location: recruitment.php'); exit;
    }
}

require_once '../includes/header.php';
?>
<div class="card">
    <div class="card-header"><span class="card-title">Create New Job Post</span></div>
    <div class="card-body">
        <?php if ($errors): ?><div class="alert alert-danger"><?php foreach($errors as $e) echo '<div>'.e($e).'</div>'; ?></div><?php endif; ?>
        <form method="POST" class="form-grid">
            <div class="form-group"><label>Job Title</label><input type="text" name="title" value="<?= e($_POST['title'] ?? '') ?>" required></div>
            <div class="form-group"><label>Company Name</label><input type="text" name="company_name" value="<?= e($_POST['company_name'] ?? '') ?>" required></div>
            <div class="form-group"><label>Location</label><input type="text" name="location" value="<?= e($_POST['location'] ?? '') ?>" required></div>
            <div class="form-group"><label>Job Category</label><input type="text" name="category" value="<?= e($_POST['category'] ?? '') ?>"></div>
            <div class="form-group"><label>Employment Type</label>
                <select name="employment_type" required>
                    <option value="full_time">Full-time</option>
                    <option value="part_time">Part-time</option>
                    <option value="contractual">Contractual</option>
                    <option value="internship">Internship</option>
                </select>
            </div>
            <div class="form-group"><label>Salary Range</label><input type="text" name="salary_range" value="<?= e($_POST['salary_range'] ?? '') ?>"></div>
            <div class="form-group full"><label>Job Description</label><textarea name="description"><?= e($_POST['description'] ?? '') ?></textarea></div>
            <div class="form-group full"><label>Responsibilities</label><textarea name="responsibilities"><?= e($_POST['responsibilities'] ?? '') ?></textarea></div>
            <div class="form-group full"><label>Qualifications</label><textarea name="qualifications"><?= e($_POST['qualifications'] ?? '') ?></textarea></div>
            <div class="form-group"><label>Application Deadline</label><input type="date" name="application_deadline" value="<?= e($_POST['application_deadline'] ?? '') ?>"></div>
            <div class="form-group full"><button type="submit" class="btn btn-primary">Publish Job</button></div>
        </form>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>