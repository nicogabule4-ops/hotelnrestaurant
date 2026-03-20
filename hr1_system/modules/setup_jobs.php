<?php
require_once '../includes/db.php';
$db = getDB();

$queries = [
    // jobs table
    "CREATE TABLE IF NOT EXISTS jobs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        job_no VARCHAR(20) NOT NULL UNIQUE,
        title VARCHAR(150) NOT NULL,
        company_name VARCHAR(150) NOT NULL,
        location VARCHAR(150) NOT NULL,
        category VARCHAR(100) DEFAULT NULL,
        employment_type ENUM('full_time','part_time','contractual','internship') DEFAULT 'full_time',
        salary_range VARCHAR(100) DEFAULT NULL,
        description TEXT,
        responsibilities TEXT,
        qualifications TEXT,
        application_deadline DATE,
        posted_by INT,
        posted_date DATETIME DEFAULT CURRENT_TIMESTAMP,
        status ENUM('draft','published','closed') DEFAULT 'published',
        FOREIGN KEY (posted_by) REFERENCES users(id) ON DELETE SET NULL
    );",
    // applications table
    "CREATE TABLE IF NOT EXISTS job_applications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        job_id INT NOT NULL,
        applicant_name VARCHAR(150) NOT NULL,
        email VARCHAR(150) NOT NULL,
        phone VARCHAR(50) DEFAULT NULL,
        resume_filename VARCHAR(255) DEFAULT NULL,
        cover_letter TEXT,
        submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        status ENUM('submitted','accepted','rejected') DEFAULT 'submitted',
        FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
    );"
];

$errors = [];
foreach ($queries as $q) {
    if (!$db->query($q)) {
        $errors[] = $db->error;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Setup Jobs</title></head>
<body>
<h1>Job Portal Setup</h1>
<?php if ($errors): ?>
    <div style="color:red;"><h2>Errors:</h2><ul><?php foreach($errors as $e) echo "<li>".htmlspecialchars($e)."</li>"; ?></ul></div>
<?php else: ?>
    <p>Tables created or already exist. <a href="../index.php">Return to dashboard</a>.</p>
<?php endif; ?>
</body>
</html>