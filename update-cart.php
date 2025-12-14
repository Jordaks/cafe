<?php
session_start();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $index = $_POST['index'] ?? null;
    $change = $_POST['change'] ?? 0;

    if ($index !== null && isset($_SESSION['cart'][$index])) {
        $_SESSION['cart'][$index]['quantity'] += $change;

        // Remove item if quantity is 0 or less
        if ($_SESSION['cart'][$index]['quantity'] <= 0) {
            array_splice($_SESSION['cart'], $index, 1);
        }
    }

    // Calculate cart data for response
    $cartCount = count($_SESSION['cart']);
    $cartTotal = 0;
    $cartItems = [];

    foreach ($_SESSION['cart'] as $idx => $item) {
        $subtotal = $item['price'] * $item['quantity'];
        $cartTotal += $subtotal;
        $cartItems[] = [
            'index' => $idx,
            'name' => $item['name'],
            'price' => $item['price'],
            'image' => $item['image'],
            'size' => $item['size'] ?? '',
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
