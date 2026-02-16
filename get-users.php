<?php

require_once 'db.php';

header("Content-Type: application/json");

$stmt = $conn->prepare("SELECT * FROM users");
$stmt->execute();

$users = $stmt->fetchAll();

echo json_encode($users);