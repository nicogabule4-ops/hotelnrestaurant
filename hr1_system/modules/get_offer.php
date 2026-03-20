<?php
require_once '../includes/db.php';
$id = (int)($_GET['id'] ?? 0);
$db = getDB();
$stmt = $db->prepare('SELECT offer_letter FROM applicants WHERE id = ?');
$stmt->bind_param('i',$id);
$stmt->execute();
$offer = $stmt->get_result()->fetch_assoc();
echo $offer ? $offer['offer_letter'] : '';
