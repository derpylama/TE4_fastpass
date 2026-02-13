<?php

require_once 'db.php';
require_once 'logger.php';

header("Content-Type: application/json");

$logger = new Logger(__DIR__ . DIRECTORY_SEPARATOR ."log_worker.php", __DIR__ . DIRECTORY_SEPARATOR . 'order.log');

$promotionCodes = json_decode(file_get_contents(__DIR__ . "\promotion_codes.json"), true);

$requestData = json_decode(file_get_contents("php://input"), true);

$productPrice = 0;
$productStock = 0;
$productId = null;

$priceDiscount = null;

if ($_SERVER['REQUEST_METHOD'] !=='POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method not allowed. Use POST."]);
    exit;
}

if (!isset($requestData['username']) || empty($requestData['username'])) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Username is required."]);
    exit;
}


// Check if the user provided either productname or productid, but not both. If id is provided then it sets the productId variable
if ((!isset($requestData['productname']) || empty($requestData['productname'])) && (!isset($requestData["productid"]) || empty($requestData["productid"]))) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "productname or productid is required."]);
    exit;
} else if (isset($requestData['productname']) && isset($requestData['productid'])) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Provide either productname or productid, not both."]);
    exit;
} else if (isset($requestData['productid'])) {
    $productId = $requestData['productid'];
} else if (isset($requestData['productname'])) {
    $productName = $requestData['productname'];
}

try {
    $username = $requestData['username'];
    $userId = 0;
    $userBalance = 0;
    
    $checkUserStmt = $conn->prepare("SELECT * FROM users WHERE username = :username FOR UPDATE");
    
    $checkUserStmt->bindParam(':username', $username);
    
    $checkUserStmt->execute();
    
    if ($checkUserStmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "User not found."]);
        exit;
    } else {
        $user = $checkUserStmt->fetch();
        $userId = $user['id'];
        $userBalance = $user['balance'];
    }
    

    if (isset($productId)) {
        $checkProductStmt = $conn->prepare("SELECT * FROM products WHERE id = :productId FOR UPDATE");
        $checkProductStmt->bindParam(':productId', $productId);
    } else {

        $checkProductStmt = $conn->prepare("SELECT * FROM products WHERE name = :productname FOR UPDATE");
        
        $checkProductStmt->bindParam(':productname', $productName);
    }
    
    $checkProductStmt->execute();

    if ($checkProductStmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Product not found."]);
        exit;
    } else {
        $product = $checkProductStmt->fetch();
        $productPrice = $product['price'];
        $productStock = $product['stock_count'];

        if ($productId === null) {
            $productId = $product['id'];
        }
    }

    if ($productStock == 0) {
        http_response_code(400);
        $logger->info("Order failed due to out of stock", ["username" => $username, "product" => $productName ?? $productId]);
        echo json_encode(["success" => false, "message" => "Product is out of stock."]);
        exit;
    }

    if (!empty($requestData["promotioncode"])) {

        $inputCode = $requestData["promotioncode"];
        $discount = null;

        foreach ($promotionCodes["codes"] as $promo) {
            if ($promo["code"] === $inputCode) {
                $discount = (float)$promo["discount"];
                break;
            }
        }

        if ($discount === null) {
            http_response_code(400);
            echo json_encode([
                "success" => false,
                "message" => "Invalid promotion code."
            ]);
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
    $updateStockStmt->bindParam(':productId', $productId);
    
    if (!$updateStockStmt->execute()) {
        $conn->rollBack();
        http_response_code(500);
        // $logger->error("Failed to update product stock", ["username" => $username, "product" => $productName ?? $productId]);
        $logger->logAsync("ERROR", "Failed to update product stock", ["username" => $username, "product" => $productName ?? $productId]);
        echo json_encode(["success" => false, "message" => "Failed to update product stock."]);
        exit;
    }
    
    
    $updateUserBalanceStmt = $conn->prepare("UPDATE users SET balance = balance - :price WHERE id = :userId AND balance >= :price");
    $updateUserBalanceStmt->bindParam(':price', $productPrice);
    $updateUserBalanceStmt->bindParam(':userId', $userId);
    
    $updateUserBalanceStmt->execute();
    
    if ($priceDiscount !== 100) {
        if ($updateUserBalanceStmt->rowCount() === 0) {
            if ($userBalance < $productPrice) {
                $conn->rollBack();
                http_response_code(400);
                // $logger->info("Order failed due to insufficient balance", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
                $logger->logAsync("INFO", "Order failed due to insufficient balance", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
                echo json_encode(["success" => false, "message" => "Insufficient balance."]);
                exit;
            } else {
                $conn->rollBack();
                http_response_code(500);
                // $logger->error("Failed to update user balance", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
                $logger->logAsync("ERROR", "Failed to update user balance", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
                echo json_encode(["success" => false, "message" => "Failed to update user balance."]);
                exit;
            }
        }
    }
    
    // Prepare the order insertion statement
    $insertOrderStmt = $conn->prepare("INSERT INTO orders (user_id, product_id, total_amount, order_date) VALUES (:userId, :productId, :price, NOW())");
    $insertOrderStmt->bindParam(':userId', $userId);
    $insertOrderStmt->bindParam(':productId', $productId);
    $insertOrderStmt->bindParam(':price', $productPrice);
    
    if (!$insertOrderStmt->execute()) {
        $conn->rollBack();
        http_response_code(500);
        // $logger->error("Failed to create order", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
        $logger->logAsync("ERROR", "Failed to create order", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
        echo json_encode(["success" => false, "message" => "Failed to create order."]);
        exit;
    }
    
    $conn->commit();

    if ($priceDiscount !== null) {
        // $logger->info("Order placed with promotion code", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice, "promotioncode" => $inputCode, "discount" => $discount . "%"]);
        $logger->logAsync("INFO", "Order placed with promotion code", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice, "promotioncode" => $inputCode, "discount" => $discount . "%"]);
    } else {
        // $logger->info("Order placed", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
        $logger->logAsync("INFO", "Order placed", ["username" => $username, "product" => $productName ?? $productId, "price" => $productPrice]);
    }

    echo json_encode([
        "success" => true,
        "message" => "Order placed successfully.",
        "order" => [
            "username" => $username,
            "product" => $productName ?? $productId,
            "price" => $productPrice,
            "promotioncode" => $inputCode ?? null,
            "discount" => $discount ?? null
        ]
    ]);
} catch (Exception $e) {

    $errorCode = $e->getCode();

    switch ($errorCode) {
        case 1213: // Deadlock
            $conn->rollBack();
            $logger->logAsync("ERROR", "Deadlock detected, retrying transaction", ["username" => $username, "product" => $productName ?? $productId]);
            exit;
            break;

        case 45000: // Duplicate request
            $conn->rollBack();
            $logger->logAsync("ERROR", "Duplicate order detected", ["username" => $username, "product" => $productName ?? $productId]);
            echo json_encode(["success" => false, "message" => "Duplicate order detected. Please try again."]);
            exit;
            break;
        default:
            $conn->rollBack();
            $logger->logAsync("ERROR", "Order processing failed", ["username" => $username, "product" => $productName ?? $productId, "error" => $e->getMessage()]);
            exit;
            break;
    }

}