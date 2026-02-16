<?php

require_once "db.php";
require_once "logger.php";

header("Content-Type: application/json");

$logger = new Logger(__DIR__ . DIRECTORY_SEPARATOR ."log_worker.php", __DIR__ . DIRECTORY_SEPARATOR . "order.log");

$promotionCodes = json_decode(file_get_contents(__DIR__ . "\promotion_codes.json"), true);

$requestData = json_decode(file_get_contents("php://input"), true);

$productPrice = 0;
$productStock = 0;
$productId = null;
$productName = null;

$priceDiscount = null;
$inputCode = null;

$username = null;
$userId = 0;
$userBalance = 0;

$orderId = null;

try {
    if ($_SERVER["REQUEST_METHOD"] !=="POST") {
        throw new Exception("Request method not allowed", 405);
        exit;
    }

    // Check if the either username or user_id is provided, but not both. If id is provided then it sets the userId variable
    if ((!isset($requestData["username"]) || empty($requestData["username"])) && (!isset($requestData["user_id"]) || empty($requestData["user_id"]))) {
        throw new Exception("username or user_id is required", 400);
        exit;
    } else if (isset($requestData["username"]) && isset($requestData["user_id"])) {
        throw new Exception("Provide either username or user_id, not both", 400);
        exit;
    } else if (isset($requestData["user_id"])) {
        $userId = $requestData["user_id"];
    } else if (isset($requestData["username"])) {
        $username = $requestData["username"];
    }


    // Check if the user provided either productname or productid, but not both. If id is provided then it sets the productId variable
    if ((!isset($requestData["product_name"]) || empty($requestData["product_name"])) && (!isset($requestData["product_id"]) || empty($requestData["product_id"]))) {
        throw new Exception("Product_name or product_id is required", 400);
        exit;
    } else if (isset($requestData["product_name"]) && isset($requestData["product_id"])) {
        throw new Exception("Provide either product_name or product_id, not both", 400);
        exit;
    } else if (isset($requestData["product_id"])) {
        $productId = $requestData["product_id"];
    } else if (isset($requestData["product_name"])) {
        $productName = $requestData["product_name"];
    }
    
    if ($username !== null) {    
        $checkUserStmt = $conn->prepare("SELECT * FROM users WHERE username = :username FOR UPDATE");
        
        $checkUserStmt->bindParam(":username", $username);
    } else {
        $checkUserStmt = $conn->prepare("SELECT * FROM users WHERE id = :userId FOR UPDATE");
        
        $checkUserStmt->bindParam(":userId", $userId);
    }
    $checkUserStmt->execute();
    
    if ($checkUserStmt->rowCount() === 0) {
        throw new Exception("User not found", 404);

        exit;
    } else {
        $user = $checkUserStmt->fetch();
        $userId = $user["id"];
        $userBalance = $user["balance"];
    }
    
    // Change sql statement depending on whether productId or productName is provided. It also sets the productId variable if only productName is provided
    if (isset($productId)) {
        $checkProductStmt = $conn->prepare("SELECT * FROM products WHERE id = :productId FOR UPDATE");
        $checkProductStmt->bindParam(":productId", $productId);
    } else {

        $checkProductStmt = $conn->prepare("SELECT * FROM products WHERE name = :productname FOR UPDATE");
        
        $checkProductStmt->bindParam(":productname", $productName);
    }
    
    $checkProductStmt->execute();

    if ($checkProductStmt->rowCount() === 0) {
        throw new Exception("Product not found", 404);
        exit;
    } else {
        $product = $checkProductStmt->fetch();
        $productPrice = $product["price"];
        $productStock = $product["stock_count"];

        if ($productId === null) {
            $productId = $product["id"];
        }
    }

    if ($productStock == 0) {
        throw new Exception("Product is out of stock", 409);
        exit;
    }

    if (!empty($requestData["promotion_code"])) {

        $inputCode = $requestData["promotion_code"];
        $discount = null;

        foreach ($promotionCodes["codes"] as $promo) {
            if ($promo["code"] === $inputCode) {
                $discount = (float)$promo["discount"];
                break;
            }
        }

        if ($discount === null) {
            throw new Exception("Invalid promotion code", 400);
            exit;
        }
        
        if ($discount < 100) {
            // If discount is percentage:
            $productPrice = $productPrice - ($productPrice * ($discount / 100));
        } else if ($discount == 100) {
            $priceDiscount = 100;
        }

    }
    
    $conn->beginTransaction();
    
    $updateStockStmt = $conn->prepare("UPDATE products SET stock_count = stock_count - 1 WHERE id = :productId AND stock_count > 0");
    $updateStockStmt->bindParam(":productId", $productId);
    
    if (!$updateStockStmt->execute()) {
        throw new Exception("Failed to update product stock", 500);
        exit;
    }
    
    
    $updateUserBalanceStmt = $conn->prepare("UPDATE users SET balance = balance - :price WHERE id = :userId AND balance >= :price");
    $updateUserBalanceStmt->bindParam(":price", $productPrice);
    $updateUserBalanceStmt->bindParam(":userId", $userId);
    
    
    if ($priceDiscount != 100) {
        $updateUserBalanceStmt->execute();
        if ($updateUserBalanceStmt->rowCount() === 0) {
            if ($userBalance < $productPrice) {
                throw new Exception("Insufficient balance", 402);
                exit;
            } else {
                throw new Exception("Failed to update user balance", 500);
                exit;
            }
        }
    }
    
    // Prepare the order insertion statement
    $insertOrderStmt = $conn->prepare("INSERT INTO orders (user_id, product_id, total_amount, order_date) VALUES (:userId, :productId, :price, NOW())");
    $insertOrderStmt->bindParam(":userId", $userId);
    $insertOrderStmt->bindParam(":productId", $productId);
    $insertOrderStmt->bindParam(":price", $productPrice);
    
    if (!$insertOrderStmt->execute()) {

        throw new Exception("Failed to create order", 500);
        exit;
    }
    
    $orderId = $conn->lastInsertId();

    $conn->commit();

    
    
    // Dynamically build order data depending on what is provided
    $orderData = [
        "product_price" => $productPrice,
        "paid" => ($priceDiscount == 100) ? 0 : $productPrice,
        "promotion_code" => $inputCode ?? null,
        "discount" => ($priceDiscount) ? $priceDiscount . "%" : null,
        "order_id" => $orderId
    ];

    if ($priceDiscount !== null) {
        $logger->logAsync("INFO", "Order placed with promotion code", $orderData);
    } else {
        $logger->logAsync("INFO", "Order placed", $orderData);
    }

    if ($username !== null) {
        $orderData["username"] = $username;
    } else {
        $orderData["user_id"] = $userId;
    }

    if ($productName !== null) {
        $orderData["product_name"] = $productName;
    } else {
        $orderData["product_id"] = $productId;
    }

    echo json_encode([
        "success" => true,
        "message" => "Order placed successfully.",
        "order" => $orderData
    ]);
} catch (Exception $e) {

    $errorCode = $e->getCode();

    $errorContext = [
        "username" => $username,
        "user_id" => $userId,
        "product_name" => $productName,
        "product_id" => $productId,
        "order_id" => $orderId
    ];

    switch ($errorCode) {
        case 500: // General server error
            $conn->rollBack();
            $logger->logAsync("ERROR", $e->getMessage(), $errorContext);
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "An error occurred while processing your order. Please try again."]);
            exit;
            break;

        case 1213: // Database Deadlock
            $conn->rollBack();
            $logger->logAsync("ERROR", "Deadlock detected, retrying transaction", $errorContext);
            exit;
            break;

        case 45000: // Duplicate sql query
            $conn->rollBack();
            $logger->logAsync("ERROR", "Duplicate order detected", $errorContext);
            echo json_encode(["success" => false, "message" => "Duplicate order detected. Please try again."]);
            exit;
            break;
        default: // Other errors like validation errors, insufficient balance, out of stock, etc.
            http_response_code($errorCode);

            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            $logger->logAsync("ERROR", $e->getMessage(), $errorContext);

            echo json_encode(["success" => false, "message" => $e->getMessage()]);

            exit;
            break;
    }

}