<?php
// db.php - Database Configuration

define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'hr_system');

function getDB() {
    static $conn = null;
    if ($conn === null) {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        if ($conn->connect_error) {
            die(json_encode(['error' => 'Database connection failed: ' . $conn->connect_error]));
        }
        $conn->set_charset('utf8mb4');
    }
    return $conn;
}

// Helper: Generate unique number
function generateNo($prefix, $table, $column) {
    $db = getDB();
    $year = date('Y');
    $result = $db->query("SELECT COUNT(*) as cnt FROM `$table` WHERE YEAR(created_at) = $year");
    $row = $result->fetch_assoc();
    $num = str_pad($row['cnt'] + 1, 3, '0', STR_PAD_LEFT);
    return "$prefix-$year-$num";
}

// Helper: Safe escape
function e($val) {
    return htmlspecialchars($val ?? '', ENT_QUOTES, 'UTF-8');
}

// Start session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Auth check — UNCOMMENT in production
// if (!isset($_SESSION['user_id'])) {
//     header('Location: login.php');
//     exit;
// }

// For demo: set a default session user
if (!isset($_SESSION['user_id'])) {
    $_SESSION['user_id'] = 2;
    $_SESSION['user_name'] = 'HR Manager';
    $_SESSION['user_role'] = 'hr_manager';
}
?>