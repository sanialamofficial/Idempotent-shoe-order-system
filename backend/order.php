<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, X-Idempotency-Key");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => "error", "message" => "Method not allowed"]);
    exit;
}

// 1. Header & Input Validation
$idempotencyKey = trim($_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? '');
$rawBody = file_get_contents("php://input");
$data = json_decode($rawBody, true);

if (empty($idempotencyKey) || strlen($idempotencyKey) > 64) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Valid X-Idempotency-Key header required"]);
    exit;
}

$customerName = trim($data['customer_name'] ?? '');
$productId    = (int)($data['product_id'] ?? 0);
$quantity     = (int)($data['quantity'] ?? 0);

if ($customerName === '' || $productId <= 0 || $quantity <= 0) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid order details"]);
    exit;
}

// Payload Integrity Hash (prevents reusing an idempotency key with modified payload)
$payloadHash = hash('sha256', json_encode([
    'customer_name' => $customerName,
    'product_id'    => $productId,
    'quantity'      => $quantity
]));

try {
    $pdo = new PDO("mysql:host=localhost;dbname=shoe_shop;charset=utf8mb4", "root", "", [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);

    // 2. Fast Idempotency Lookup
    $checkStmt = $pdo->prepare("SELECT * FROM orders WHERE idempotency_key = ? LIMIT 1");
    $checkStmt->execute([$idempotencyKey]);
    $existingOrder = $checkStmt->fetch();

    if ($existingOrder) {
        if ($existingOrder['payload_hash'] !== $payloadHash) {
            http_response_code(422);
            echo json_encode(["status" => "error", "message" => "Cannot reuse idempotency key with modified order payload!"]);
            exit;
        }

        http_response_code(200);
        echo json_encode([
            "status" => "success",
            "duplicate_prevented" => true,
            "message" => "Order already confirmed (duplicate prevented).",
            "order" => $existingOrder
        ]);
        exit;
    }

    // 3. Atomic Transaction with Row Locking & Unique Constraint Protection
    $pdo->beginTransaction();

    $prodStmt = $pdo->prepare("SELECT id, name, price, stock FROM products WHERE id = ? FOR UPDATE");
    $prodStmt->execute([$productId]);
    $product = $prodStmt->fetch();

    if (!$product || $product['stock'] < $quantity) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(["status" => "error", "message" => "Insufficient stock"]);
        exit;
    }

    $totalPrice = $product['price'] * $quantity;

    // INSERT IGNORE safely handles exact-millisecond race conditions
    $insertStmt = $pdo->prepare(
        "INSERT IGNORE INTO orders (idempotency_key, payload_hash, customer_name, product_id, quantity, total_price)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $insertStmt->execute([
        $idempotencyKey,
        $payloadHash,
        $customerName,
        $productId,
        $quantity,
        $totalPrice
    ]);

    $isNewInsert = ($insertStmt->rowCount() === 1);

    if ($isNewInsert) {
        $updateStock = $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id = ?");
        $updateStock->execute([$quantity, $productId]);
    }

    $pdo->commit();

    $checkStmt->execute([$idempotencyKey]);
    $finalOrder = $checkStmt->fetch();

    http_response_code($isNewInsert ? 201 : 200);
    echo json_encode([
        "status" => "success",
        "duplicate_prevented" => !$isNewInsert,
        "message" => $isNewInsert
            ? "Order confirmed! 1 pair of shoes reserved."
            : "Order was already processed!",
        "order" => $finalOrder
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Internal server error"]);
}
