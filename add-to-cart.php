<?php
session_start();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Initialize cart if not exists
    if (!isset($_SESSION['cart'])) {
        $_SESSION['cart'] = [];
    }

    $productName = $_POST['product_name'] ?? '';
    $productPrice = floatval($_POST['product_price'] ?? 0);
    $productImage = $_POST['product_image'] ?? '';
    $productSize = $_POST['product_size'] ?? '';
    $quantity = intval($_POST['quantity'] ?? 1);

    if (empty($productName) || $productPrice <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid product data']);
        exit;
    }

    // Check if item already exists in cart (same name and size)
    $found = false;
    foreach ($_SESSION['cart'] as &$item) {
        if ($item['name'] === $productName && $item['size'] === $productSize) {
            $item['quantity'] += $quantity;
            $found = true;
            break;
        }
    }
    unset($item);

    // Add new item if not found
    if (!$found) {
        $_SESSION['cart'][] = [
            'name' => $productName,
            'price' => $productPrice,
            'image' => $productImage,
            'size' => $productSize,
            'quantity' => $quantity
        ];
    }

    // Calculate cart data for response
    $cartCount = count($_SESSION['cart']);
    $cartTotal = 0;
    $cartItems = [];

    foreach ($_SESSION['cart'] as $index => $item) {
        $subtotal = $item['price'] * $item['quantity'];
        $cartTotal += $subtotal;
        $cartItems[] = [
            'index' => $index,
            'name' => $item['name'],
            'price' => $item['price'],
            'image' => $item['image'],
            'size' => $item['size'],
            'quantity' => $item['quantity'],
            'subtotal' => $subtotal
        ];
    }

    echo json_encode([
        'success' => true,
        'cart_count' => $cartCount,
        'cart_total' => $cartTotal,
        'cart_items' => $cartItems
    ]);
} else {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
}
