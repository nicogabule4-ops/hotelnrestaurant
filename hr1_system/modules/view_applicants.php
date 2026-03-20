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
$page_title = 'Job Applicants';
$current_page = 'view_applicants';
$base_path = '../';

$job_id = (int)($_GET['job'] ?? 0);
$job = null;
if ($job_id) {
    $stmt = $db->prepare('SELECT * FROM jobs WHERE id = ?');
    $stmt->bind_param('i',$job_id);
    $stmt->execute();
    $job = $stmt->get_result()->fetch_assoc();
}
if (!$job) { header('Location: recruitment.php'); exit; }

// handle actions accept/reject
if (isset($_GET['app_id']) && isset($_GET['action'])) {
    $app_id = (int)$_GET['app_id'];
    $act = $_GET['action'] === 'accept' ? 'accepted' : 'rejected';
    $stmt = $db->prepare('UPDATE job_applications SET status = ? WHERE id = ?');
    $stmt->bind_param('si',$act,$app_id);
    $stmt->execute();
    header('Location: view_applicants.php?job='.$job_id);
    exit;
}

$stmt = $db->prepare('SELECT * FROM job_applications WHERE job_id = ? ORDER BY submitted_at DESC');
$stmt->bind_param('i',$job_id);
$stmt->execute();
$applications = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

require_once '../includes/header.php';
?>
<div class="card">
    <div class="card-header">
        <span class="card-title">Applicants for "<?= e($job['title']) ?>"</span>
        <a href="recruitment.php" class="btn btn-outline">Back to Recruitment</a>
    </div>
    <div class="table-wrapper">
        <table>
            <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Resume</th><th>Date</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
                <?php foreach($applications as $app): ?>
                <tr>
                    <td><?= e($app['applicant_name']) ?></td>
                    <td><?= e($app['email']) ?></td>
                    <td><?= e($app['phone']) ?></td>
                    <td><?php if($app['resume_filename']): ?><a href="../uploads/<?= e($app['resume_filename']) ?>" target="_blank">View</a><?php else: ?>-<?php endif; ?></td>
                    <td><?= date('M d, Y', strtotime($app['submitted_at'])) ?></td>
                    <td><?= ucfirst($app['status']) ?></td>
                    <td>
                        <?php if($app['status']=='submitted'): ?>
                        <a href="view_applicants.php?job=<?= $job_id ?>&app_id=<?= $app['id'] ?>&action=accept" class="btn btn-sm btn-success">Accept</a>
                        <a href="view_applicants.php?job=<?= $job_id ?>&app_id=<?= $app['id'] ?>&action=reject" class="btn btn-sm btn-danger">Reject</a>
                        <?php else: ?>
                        -
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>