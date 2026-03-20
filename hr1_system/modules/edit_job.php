<?php
require_once '../includes/db.php';
if (!isset($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }
$db = getDB();
function tableExists($db, $name){
    $r = $db->query("SHOW TABLES LIKE '".$db->real_escape_string($name)."'");
    return $r && $r->num_rows>0;
}
if (!tableExists($db,'jobs')) {
    header('Location: setup_jobs.php'); exit;
}
$page_title = 'Edit Job';
$current_page = 'hr_jobs';
$base_path = '../';

$id = (int)($_GET['id'] ?? 0);
$job = null;
if ($id) {
    $stmt = $db->prepare('SELECT * FROM jobs WHERE id = ?');
    $stmt->bind_param('i',$id);
    $stmt->execute();
    $job = $stmt->get_result()->fetch_assoc();
}
if (!$job) { header('Location: recruitment.php'); exit; }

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
    $status = $_POST['status'] ?? 'published';

    if ($title === '') $errors[] = 'Job title required';
    if ($company === '') $errors[] = 'Company name required';
    if ($location === '') $errors[] = 'Location required';

    if (!$errors) {
        $stmt = $db->prepare('UPDATE jobs SET title=?, company_name=?, location=?, category=?, employment_type=?, salary_range=?, description=?, responsibilities=?, qualifications=?, application_deadline=?, status=? WHERE id=?');
        $stmt->bind_param('sssssssssssi',$title,$company,$location,$category,$type,$salary,$description,$responsibilities,$qualifications,$deadline,$status,$id);
        $stmt->execute();
        header('Location: recruitment.php'); exit;
    }
}

require_once '../includes/header.php';
?>
<div class="card">
    <div class="card-header"><span class="card-title">Edit Job Post</span></div>
    <div class="card-body">
        <?php if ($errors): ?><div class="alert alert-danger"><?php foreach($errors as $e) echo '<div>'.e($e).'</div>'; ?></div><?php endif; ?>
        <form method="POST" class="form-grid">
            <div class="form-group"><label>Job Title</label><input type="text" name="title" value="<?= e($_POST['title'] ?? $job['title']) ?>" required></div>
            <div class="form-group"><label>Company Name</label><input type="text" name="company_name" value="<?= e($_POST['company_name'] ?? $job['company_name']) ?>" required></div>
            <div class="form-group"><label>Location</label><input type="text" name="location" value="<?= e($_POST['location'] ?? $job['location']) ?>" required></div>
            <div class="form-group"><label>Job Category</label><input type="text" name="category" value="<?= e($_POST['category'] ?? $job['category']) ?>"></div>
            <div class="form-group"><label>Employment Type</label>
                <select name="employment_type" required>
                    <?php $opts = ['full_time'=>'Full-time','part_time'=>'Part-time','contractual'=>'Contractual','internship'=>'Internship'];
                    foreach($opts as $val=>$label): ?>
                        <option value="<?= $val ?>" <?= (($_POST['employment_type'] ?? $job['employment_type'])===$val)?'selected':'' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label>Salary Range</label><input type="text" name="salary_range" value="<?= e($_POST['salary_range'] ?? $job['salary_range']) ?>"></div>
            <div class="form-group full"><label>Job Description</label><textarea name="description"><?= e($_POST['description'] ?? $job['description']) ?></textarea></div>
            <div class="form-group full"><label>Responsibilities</label><textarea name="responsibilities"><?= e($_POST['responsibilities'] ?? $job['responsibilities']) ?></textarea></div>
            <div class="form-group full"><label>Qualifications</label><textarea name="qualifications"><?= e($_POST['qualifications'] ?? $job['qualifications']) ?></textarea></div>
            <div class="form-group"><label>Application Deadline</label><input type="date" name="application_deadline" value="<?= e($_POST['application_deadline'] ?? $job['application_deadline']) ?>"></div>
            <div class="form-group"><label>Status</label>
                <select name="status">
                    <option value="published" <?= ($job['status']=='published')?'selected':'' ?>>Published</option>
                    <option value="draft" <?= ($job['status']=='draft')?'selected':'' ?>>Draft</option>
                    <option value="closed" <?= ($job['status']=='closed')?'selected':'' ?>>Closed</option>
                </select>
            </div>
            <div class="form-group full"><button type="submit" class="btn btn-primary">Save Changes</button></div>
        </form>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>