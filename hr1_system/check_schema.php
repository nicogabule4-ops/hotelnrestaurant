<?php
require_once 'includes/db.php';
$db = getDB();
$result = $db->query('DESCRIBE applicants');
while ($row = $result->fetch_assoc()) {
    echo $row['Field'] . ' - ' . $row['Type'] . PHP_EOL;
}
