<?php

require_once 'db.php';

header("Content-Type: application/json");

$stmt = $conn->prepare("SELECT * FROM products");
$stmt->execute();

$products = $stmt->fetchAll();

echo json_encode($products);