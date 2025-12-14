<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

include 'dbcavecafe.php'; // Database connection

// Check if connection exists
if (!$conn || !($conn instanceof mysqli)) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $cart = json_decode($_POST['cart'], true);
    if (!is_array($cart)) {
        echo "Invalid cart data.";
        exit;
    }

    $email = $_SESSION["email"] ?? '';
    $user_email = $email; // Assign $email to $user_email
    $full_name = ($_SESSION["first_name"] ?? '') . ' ' . ($_SESSION["last_name"] ?? '');
    $address = ($_SESSION["house_number"] ?? '') . ', ' .
        ($_SESSION["zone"] ?? '') . ', ' .
        ($_SESSION["barangay"] ?? '') . ', ' .
        ($_SESSION["city"] ?? '') . ', ' .
        ($_SESSION["province"] ?? '');
    $phone = $_SESSION["phone"] ?? '';

    foreach ($cart as $item) {
        // Generate order ID
        $order_prefix = 'PCK-';
        $query = "SELECT order_id FROM pickup_orders WHERE order_id LIKE ? ORDER BY id DESC LIMIT 1";
        $check_stmt = $conn->prepare($query);
        $like_prefix = $order_prefix . '%';
        $check_stmt->bind_param('s', $like_prefix);
        $check_stmt->execute();
        $result = $check_stmt->get_result();

        $max_number = 0;
        if ($row = $result->fetch_assoc()) {
            $number = intval(substr($row['order_id'], strlen($order_prefix)));
            $max_number = $number;
        }
        $check_stmt->close();

        $order_id = $order_prefix . str_pad($max_number + 1, 3, '0', STR_PAD_LEFT);
        $cart_json = json_encode($cart);
        $total_amount = array_sum(array_map(function ($item) {
            return ($item['price'] ?? 0) * ($item['quantity'] ?? 0);
        }, $cart));

        $stmt = $conn->prepare("INSERT INTO pickup_orders (order_id, cart_items, total_amount, payment_status, status) VALUES (?, ?, ?, 'pending', 'pending')");
        $stmt->bind_param(
            "ssd",
            $order_id,
            $cart_json,
            $total_amount
        );

        if ($stmt->execute()) {
            $_SESSION['pending_order'] = $order_id;
        }
        $stmt->close();
        break; // Only create one order record for the entire cart
    }

    echo "success";
} else {
    echo "Invalid request.";
}
