<?php
session_start();
include 'dbcavecafe.php'; // Connects to the database

// Handle order placement
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['place_order'])) {
    header('Content-Type: application/json');

    try {
        // Get POST data
        $customerName = trim($_POST['customerName'] ?? '');
        $referenceNum = trim($_POST['referenceNum'] ?? '');
        $orderDate = $_POST['orderDate'] ?? '';
        $pickupTime = $_POST['pickupTime'] ?? '';
        $paymentMethod = $_POST['paymentMethod'] ?? '';

        // Validate inputs
        if (empty($customerName) || empty($referenceNum) || empty($orderDate) || empty($pickupTime)) {
            echo json_encode(['success' => false, 'message' => 'Please fill all required fields']);
            exit();
        }

        // Server-side check: ensure pickup datetime is in the future
        $pickupDateTime = DateTime::createFromFormat('Y-m-d H:i', $orderDate . ' ' . $pickupTime);
        if (!$pickupDateTime) {
            // Try with seconds if time contains seconds
            $pickupDateTime = DateTime::createFromFormat('Y-m-d H:i:s', $orderDate . ' ' . $pickupTime);
        }
        $now = new DateTime();
        if ($pickupDateTime && $pickupDateTime <= $now) {
            echo json_encode(['success' => false, 'message' => 'Pickup date and time must be in the future. Please choose a later time.']);
            exit();
        }

        // Check cart
        if (empty($_SESSION['cart'])) {
            echo json_encode(['success' => false, 'message' => 'Cart is empty']);
            exit();
        }

        // Check database connection
        if (!$conn) {
            throw new Exception('Database connection not established');
        }

        // Map payment method values to match ENUM in database
        $paymentMethodDb = $paymentMethod;
        if ($paymentMethod === 'paymaya') {
            $paymentMethodDb = 'maya';
        } elseif ($paymentMethod === 'bpi') {
            $paymentMethodDb = 'bank transfer';
        }

        // Generate unique Receipt ID
        $receiptId = 'PU-' . strtoupper(uniqid());

        // Calculate total
        $totalAmount = 0;
        foreach ($_SESSION['cart'] as $item) {
            $totalAmount += $item['price'] * $item['quantity'];
        }

        // Insert each cart item as a separate row in the pickup table
        $conn->begin_transaction();

        try {
            $stmt = $conn->prepare("INSERT INTO pickup (
                item_name,
                quantity,
                price,
                payment_method,
                full_name,
                reference_number,
                pickup_date,
                pickup_time,
                total_amount
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

            if (!$stmt) {
                throw new Exception('Database prepare failed: ' . $conn->error);
            }

            foreach ($_SESSION['cart'] as $item) {
                $itemTotal = $item['price'] * $item['quantity'];

                $stmt->bind_param(
                    'sidsssssi',
                    $item['name'],
                    $item['quantity'],
                    $item['price'],
                    $paymentMethodDb,
                    $customerName,
                    $referenceNum,
                    $orderDate,
                    $pickupTime,
                    $itemTotal
                );

                if (!$stmt->execute()) {
                    throw new Exception('Database insert failed: ' . $stmt->error);
                }
            }

            $stmt->close();
            $conn->commit();
        } catch (Exception $e) {
            $conn->rollback();
            throw $e;
        }

        // Payment method names for display
        $paymentMethodNames = [
            'gcash' => 'GCash',
            'maya' => 'Maya',
            'paymaya' => 'Maya',
            'bank transfer' => 'BPI Bank Transfer',
            'bpi' => 'BPI Bank Transfer'
        ];
        $paymentMethodDisplayName = $paymentMethodNames[$paymentMethod] ?? $paymentMethod;

        // Prepare receipt data
        $receiptData = [
            'receiptId' => $receiptId,
            'customerName' => $customerName,
            'referenceNum' => $referenceNum,
            'orderDate' => $orderDate,
            'pickupTime' => $pickupTime,
            'paymentMethod' => $paymentMethodDisplayName,
            'cartItems' => $_SESSION['cart'],
            'total' => $totalAmount,
            'orderTime' => date('F d, Y h:i A')
        ];

        // Clear cart
        $_SESSION['cart'] = [];

        echo json_encode([
            'success' => true,
            'message' => 'Order placed successfully!',
            'receipt' => $receiptData
        ]);
        exit();
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Error: ' . $e->getMessage()
        ]);
        exit();
    }
}

// Handle continue to booking
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['continue_to_booking'])) {
    header('Content-Type: application/json');

    try {
        $cartData = $_POST['cart_data'] ?? '';

        if (empty($cartData)) {
            echo json_encode(['success' => false, 'message' => 'Cart data is empty']);
            exit();
        }

        $cartItems = json_decode($cartData, true);

        // Calculate total amount and quantity
        $totalAmount = 0;
        $totalQty = 0;
        foreach ($cartItems as $item) {
            $totalAmount += $item['price'] * $item['quantity'];
            $totalQty += $item['quantity'];
        }

        // Convert cart items to JSON
        $orderJson = json_encode($cartItems);

        // Check database connection
        if (!$conn) {
            throw new Exception('Database connection not established');
        }

        if (!$stmt) {
            throw new Exception('Database prepare failed: ' . $conn->error);
        }

        // Placeholder values - will be updated when booking form is submitted
        $placeholder_type = 'Pending';
        $placeholder_name = 'Pending';
        $placeholder_email = 'pending@email.com';
        $placeholder_count = 0;
        $placeholder_date = date('Y-m-d');
        $placeholder_time = '00:00:00';
        $placeholder_requests = '';

        $stmt->bind_param(
            'ssissssssid',
            $placeholder_type,
            $placeholder_name,
            $placeholder_email,
            $placeholder_count,
            $placeholder_date,
            $placeholder_time,
            $placeholder_time,
            $placeholder_requests,
            $orderJson,
            $totalQty,
            $totalAmount
        );

        if (!$stmt->execute()) {
            throw new Exception('Database insert failed: ' . $stmt->error);
        }

        // Store the order_book ID in session
        $_SESSION['order_book_id'] = $conn->insert_id;
        $_SESSION['booking_cart'] = $cartItems;

        $stmt->close();

        echo json_encode(['success' => true, 'message' => 'Order saved, continue to booking']);
        exit();
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Error: ' . $e->getMessage()
        ]);
        exit();
    }
}

// Handle quantity update via AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_quantity'])) {
    $index = intval($_POST['item_index']);
    $quantity = intval($_POST['new_quantity']);

    if (isset($_SESSION['cart'][$index]) && $quantity > 0) {
        $_SESSION['cart'][$index]['quantity'] = $quantity;
    }
    exit();
}

// Handle item removal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_item'])) {
    $index = intval($_POST['item_index']);

    if (isset($_SESSION['cart'][$index])) {
        unset($_SESSION['cart'][$index]);
        $_SESSION['cart'] = array_values($_SESSION['cart']);
    }

    header("Location: cart.php");
    exit();
}

// Initialize cart if not exists
if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

// Handle size update
if (isset($_POST['update_size'])) {
    $index = $_POST['item_index'];
    $size = $_POST['size'];
    if (isset($_SESSION['cart'][$index])) {
        $_SESSION['cart'][$index]['size'] = $size;
        // Update price based on size
        $basePrice = $_SESSION['cart'][$index]['base_price'] ?? $_SESSION['cart'][$index]['price'];
        $_SESSION['cart'][$index]['base_price'] = $basePrice;

        // Size pricing multipliers
        $multipliers = [
            'Short' => 0.8,
            'Tall' => 1.0,
            'Grande' => 1.3
        ];

        if (isset($multipliers[$size])) {
            $_SESSION['cart'][$index]['price'] = $basePrice * $multipliers[$size];
        }
    }
    header('Location: cart.php');
    exit();
}

// Calculate totals
$subtotal = 0;
foreach ($_SESSION['cart'] as $item) {
    $subtotal += $item['price'] * $item['quantity'];
}
$total = $subtotal; // No tax
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0, user-scalable=yes">
    <title>Shopping Cart - The Malvar Bat Cave Cafe</title>
    <link rel="icon" type="image/png" href="./images/icon.png">
    <link rel="stylesheet" href="responsive-utilities.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="coffee-landing.css?v=<?php echo time(); ?>">
    <script src="https://kit.fontawesome.com/8196c78746.js" crossorigin="anonymous"></script>
    <script src="common.js" defer></script>
    <style>
        /* Cart Page Styles */
        .cart-page {
            min-height: 100vh;
            background: linear-gradient(180deg, rgba(10, 8, 6, 0.6) 0%, rgba(15, 12, 9, 0.6) 50%, rgba(12, 9, 7, 0.6) 100%), url('images/bgbooking1.png');
            background-size: 100% 100%;
            background-position: center;
            background-repeat: no-repeat;
            padding: 100px 20px 0;
        }

        .cart-container {
            max-width: 1200px;
            margin: 0 auto;
        }

        .cart-header {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 20px;
            margin-bottom: 50px;
            max-width: 1200px;
            margin-left: auto;
            margin-right: auto;
            position: relative;
            background: transparent;
        }

        .cart-coffee-img {
            width: 250px;
            height: auto;
            flex-shrink: 0;
            animation: zoomInOut 4s ease-in-out infinite;
            filter: drop-shadow(0 5px 15px rgba(0, 0, 0, 0.3));
            transition: transform 0.3s ease;
        }

        .cart-coffee-img:hover {
            animation-play-state: paused;
            transform: scale(1.05);
        }

        @keyframes zoomInOut {

            0%,
            100% {
                transform: scale(1);
            }

            50% {
                transform: scale(1.08);
            }
        }

        .cart-text-box {
            background: #e8d4a8;
            border: 5px solid #1a1a1a;
            border-radius: 60px;
            padding: 30px 70px;
            box-shadow: 8px 8px 0px #1a1a1a;
            flex: 1;
            max-width: 900px;
        }

        .cart-header h1 {
            font-family: 'Donau', 'Arial Black', sans-serif;
            font-size: 36px;
            text-align: center;
            margin: 0;
            font-weight: 700;
            color: #1a1a1a;
            text-transform: uppercase;
            line-height: 1.3;
        }

        .cart-header p {
            text-align: center;
            margin: 10px 0 0 0;
            color: #1a1a1a;
            font-size: 16px;
            font-weight: 500;
        }

        .coffee-beans-top {
            position: absolute;
            top: -30px;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            gap: 20px;
        }

        .coffee-beans-top .bean {
            font-size: 25px;
            opacity: 0.4;
            animation: float 5s infinite ease-in-out;
        }

        @keyframes float {

            0%,
            100% {
                transform: translateY(0px);
            }

            50% {
                transform: translateY(-10px);
            }
        }

        /* Cart Content */
        .cart-content {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 30px;
            max-width: 1100px;
            margin: 0 auto;
            padding: 0 20px;
        }

        .cart-items-section {
            background: #e8d4a8;
            border-radius: 20px;
            padding: 40px;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.5);
            width: 100%;
        }

        .cart-items-section h2 {
            color: #2c1810;
            margin-bottom: 30px;
            font-size: 1.8rem;
            border-bottom: 3px solid #d4b896;
            padding-bottom: 15px;
        }

        .empty-cart {
            text-align: center;
            padding: 60px 20px;
            color: #666;
        }

        .empty-cart i {
            font-size: 4rem;
            color: #d4b896;
            margin-bottom: 20px;
        }

        .cart-item {
            display: grid;
            grid-template-columns: 120px 1fr auto;
            gap: 20px;
            padding: 20px;
            background: #f5ecd7;
            border-radius: 15px;
            margin-bottom: 20px;
            align-items: center;
        }

        .cart-item-image {
            width: 120px;
            height: 120px;
            border-radius: 10px;
            overflow: hidden;
        }

        .cart-item-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .cart-item-details {
            flex: 1;
        }

        .cart-item-name {
            font-size: 1.2rem;
            font-weight: 700;
            color: #2c1810;
            margin-bottom: 10px;
        }

        .cart-item-price {
            font-size: 1.1rem;
            color: #d4b896;
            font-weight: 600;
            margin-bottom: 15px;
        }

        .size-selector {
            display: flex;
            gap: 10px;
            margin-bottom: 10px;
        }

        .size-btn {
            padding: 8px 16px;
            border: 2px solid #d4b896;
            background: white;
            color: #2c1810;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.3s;
        }

        .size-btn.active {
            background: #d4b896;
            color: white;
        }

        .size-btn:hover {
            transform: translateY(-2px);
        }

        .quantity-controls {
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .qty-btn {
            width: 35px;
            height: 35px;
            border: 2px solid #d4b896;
            background: white;
            color: #2c1810;
            border-radius: 50%;
            cursor: pointer;
            font-weight: 700;
            transition: all 0.3s;
        }

        .qty-btn:hover {
            background: #d4b896;
            color: white;
        }

        .quantity-display {
            font-size: 1.1rem;
            font-weight: 700;
            min-width: 30px;
            text-align: center;
            color: #2c1810;
        }

        .cart-item-actions {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .remove-btn {
            background: #ff4444;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.3s;
        }

        .remove-btn:hover {
            background: #cc0000;
            transform: translateY(-2px);
        }

        /* Summary Section */
        .cart-summary {
            background: #e8d4a8;
            border-radius: 20px;
            padding: 40px;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.5);
            height: fit-content;
            width: 100%;
        }

        .cart-summary h2 {
            color: #2c1810;
            margin-bottom: 30px;
            font-size: 1.8rem;
            border-bottom: 3px solid #d4b896;
            padding-bottom: 15px;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 15px;
            font-size: 1.1rem;
            color: #2c1810;
        }

        .summary-row.total {
            font-size: 1.5rem;
            font-weight: 700;
            color: #d4b896;
            border-top: 2px solid #e5e7eb;
            padding-top: 15px;
            margin-top: 20px;
        }

        .checkout-btn {
            width: 100%;
            padding: 18px;
            background: linear-gradient(135deg, #d4b896 0%, #c9964c 100%);
            color: white;
            border: none;
            border-radius: 12px;
            font-size: 1.2rem;
            font-weight: 700;
            cursor: pointer;
            margin-top: 20px;
            transition: all 0.3s;
        }

        .checkout-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(212, 184, 150, 0.3);
        }

        .continue-shopping {
            width: 100%;
            padding: 15px;
            background: white;
            color: #2c1810;
            border: 2px solid #d4b896;
            border-radius: 12px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            margin-top: 15px;
            transition: all 0.3s;
        }

        .continue-shopping:hover {
            background: #f9fafb;
        }

        /* Payment Section */
        .payment-section {
            background: rgba(45, 45, 45, 0.8);
            border: 2px solid rgba(212, 184, 150, 0.3);
            padding: 40px;
            border-radius: 20px;
            margin-top: 30px;
            display: none;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.5);
        }

        .payment-section.active {
            display: block;
        }

        .payment-header-with-back {
            display: flex;
            align-items: center;
            gap: 20px;
            margin-bottom: 30px;
            position: relative;
        }

        .back-to-cart-btn {
            background: transparent;
            border: 2px solid #d4b896;
            color: #d4b896;
            padding: 10px 20px;
            border-radius: 10px;
            font-size: 0.95rem;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: all 0.3s ease;
            white-space: nowrap;
        }

        .back-to-cart-btn:hover {
            background: #d4b896;
            color: #1a1a1a;
            transform: translateX(-5px);
        }

        .back-to-cart-btn i {
            font-size: 1rem;
        }

        .payment-header-with-back h3 {
            color: #e8d5c4;
            font-size: 1.5rem;
            border-bottom: 3px solid #d4b896;
            padding-bottom: 15px;
            margin: 0;
            flex: 1;
            text-align: center;
        }

        .payment-section h3 {
            color: #e8d5c4;
            margin-bottom: 30px;
            font-size: 1.5rem;
            text-align: center;
            border-bottom: 3px solid #d4b896;
            padding-bottom: 15px;
        }

        .qr-payment-container {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
            align-items: start;
        }

        .qr-code-box {
            text-align: center;
            background: rgba(30, 30, 30, 0.9);
            padding: 30px;
            border-radius: 15px;
            border: 1px solid rgba(212, 184, 150, 0.2);
        }

        .qr-code-box h4 {
            margin-bottom: 20px;
            color: #e8d5c4;
            font-size: 1.2rem;
        }

        .qr-code-box img {
            max-width: 280px;
            width: 100%;
            height: auto;
            border: 3px solid #d4b896;
            border-radius: 15px;
        }

        .qr-code-box p {
            margin-top: 15px;
            color: #b0b0b0;
            font-size: 0.95rem;
        }

        .upload-proof-box {
            background: rgba(30, 30, 30, 0.9);
            padding: 30px;
            border-radius: 15px;
            border: 1px solid rgba(212, 184, 150, 0.2);
        }

        .upload-proof-box h4 {
            margin-bottom: 20px;
            color: #e8d5c4;
            font-size: 1.2rem;
        }

        .upload-proof-box p {
            color: #b0b0b0;
            margin-bottom: 20px;
        }

        .file-upload-wrapper {
            position: relative;
            margin: 20px 0;
        }

        .file-upload-wrapper input[type="file"] {
            display: none;
        }

        .file-upload-label {
            display: block;
            padding: 18px 25px;
            background: #d4b896;
            color: #1a1a1a;
            text-align: center;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-weight: 600;
            font-size: 1rem;
        }

        .file-upload-label:hover {
            background: #c9964c;
            transform: translateY(-2px);
        }

        .file-name-display {
            margin-top: 15px;
            color: #e8d5c4;
            font-size: 0.9rem;
            text-align: center;
        }

        .submit-payment-btn {
            width: 100%;
            padding: 18px;
            background: linear-gradient(135deg, #d4b896 0%, #c9964c 100%);
            color: white;
            border: none;
            border-radius: 12px;
            font-size: 1.2rem;
            font-weight: 700;
            cursor: pointer;
            margin-top: 25px;
            transition: all 0.3s;
        }

        .submit-payment-btn:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(212, 184, 150, 0.3);
        }

        .submit-payment-btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /* Dark Mode */
        body.dark-mode .cart-text-box {
            background: #2d2d2d;
            border-color: #404040;
            box-shadow: 8px 8px 0px #404040;
        }

        body.dark-mode .cart-header h1 {
            color: #f4dcc4;
        }

        body.dark-mode .cart-header p {
            color: #e5e5e5;
        }

        body.dark-mode .cart-items-section,
        body.dark-mode .cart-summary {
            background: #2d2d2d;
        }

        body.dark-mode .cart-items-section h2,
        body.dark-mode .cart-summary h2 {
            color: #f4dcc4;
        }

        body.dark-mode .cart-item-name {
            color: #e5e5e5;
        }

        body.dark-mode .cart-item {
            background: #1a1a1a;
        }

        body.dark-mode .size-btn,
        body.dark-mode .qty-btn,
        body.dark-mode .continue-shopping {
            background: #1a1a1a;
            color: #e5e5e5;
        }

        body.dark-mode .summary-row {
            color: #e5e5e5;
        }

        body.dark-mode .quantity-display {
            color: #e5e5e5;
        }

        /* Dark Mode - Footer */
        body.dark-mode .footer-main {
            background: #2b1a12;
        }

        body.dark-mode .footer-brand-name,
        body.dark-mode .footer-heading,
        body.dark-mode .footer-description,
        body.dark-mode .footer-contact,
        body.dark-mode .footer-links a,
        body.dark-mode .footer-copyright {
            color: #d4b896;
        }

        body.dark-mode .footer-divider {
            background: #5a3e24;
        }

        body.dark-mode .footer-social a {
            color: #d4b896;
        }

        body.dark-mode .footer-social a:hover {
            color: #f4dcc4;
        }

        /* Responsive */
        @media (max-width: 1024px) {
            .cart-content {
                grid-template-columns: 1fr;
            }

            .cart-summary {
                position: relative;
                top: 0;
            }
        }

        @media (max-width: 768px) {
            .cart-header {
                flex-direction: column;
            }

            .cart-coffee-img {
                width: 180px;
            }

            .cart-text-box {
                padding: 25px 40px;
            }

            .cart-item {
                grid-template-columns: 80px 1fr;
                gap: 15px;
            }

            .cart-item-image {
                width: 80px;
                height: 80px;
            }

            .cart-item-actions {
                grid-column: 1 / -1;
            }

            .payment-header-with-back {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }

            .payment-header-with-back h3 {
                text-align: left;
                width: 100%;
            }

            .back-to-cart-btn {
                padding: 8px 16px;
                font-size: 0.9rem;
            }
        }
    </style>
</head>

<body>
    <!-- Header -->
    <header>
        <nav class="navbar">
            <div class="logo">
                <img src="images/icon.png" alt="The Malvar Bat Cave Cafe Logo">
                <span>The Malvar Bat <span class="tique">Cave Cafe</span></span>
            </div>
            <ul class="nav-links">
                <li><a href="coffee-landing.php">Home</a></li>
                <li><a href="special-menu.php">Menu</a></li>
                <li><a href="booking.php">Booking</a></li>
            </ul>
        </nav>
    </header>

    <!-- Cart Page Content -->
    <div class="cart-page">
        <div class="cart-container">
            <div class="cart-header">
                <img src="images/themalvar.png" alt="Coffee" class="cart-coffee-img">
                <div class="cart-text-box">
                    <h1>Your Shopping Cart</h1>
                    <p>Review your items and complete your order</p>
                </div>
            </div>
            <div class="coffee-beans-top">
                <span class="bean">☕</span>
                <span class="bean">☕</span>
                <span class="bean">☕</span>
            </div>

            <div class="cart-content">
                <!-- Cart Items -->
                <form id="mainCartForm" action="cart.php" method="POST">
                    <div class="cart-items-section">
                        <h2>Cart Items (<?php echo count($_SESSION['cart']); ?>)</h2>

                        <?php if (empty($_SESSION['cart'])): ?>
                            <div class="empty-cart">
                                <i class="fa-solid fa-cart-shopping"></i>
                                <h3>Your cart is empty</h3>
                                <p>Add some delicious items to get started!</p>
                                <button class="checkout-btn" onclick="window.location.href='special-menu.php'" style="max-width: 300px; margin: 20px auto;">
                                    Browse Menu
                                </button>
                            </div>
                        <?php else: ?>
                            <?php foreach ($_SESSION['cart'] as $index => $item): ?>
                                <div class="cart-item">

                                    <!-- IMAGE -->
                                    <div class="cart-item-image">
                                        <img src="<?php echo htmlspecialchars($item['image']); ?>" alt="<?php echo htmlspecialchars($item['name']); ?>">
                                    </div>

                                    <div class="cart-item-details">

                                        <!-- NAME + PRICE -->
                                        <div name="nameItem" class="cart-item-name"><?php echo htmlspecialchars($item['name']); ?></div>
                                        <div name="priceItem" class="cart-item-price">₱<?php echo number_format($item['price'], 2); ?></div>

                                        <!-- QUANTITY BUTTONS -->
                                        <div class="quantity-controls">
                                            <button type="button"
                                                onclick="changeQuantity(<?php echo $index; ?>, -1)"
                                                class="qty-btn"
                                                <?php echo $item['quantity'] <= 1 ? 'disabled' : ''; ?>>
                                                -
                                            </button>

                                            <span name="quantityItem" class="quantity-display"><?php echo $item['quantity']; ?></span>

                                            <button type="button"
                                                onclick="changeQuantity(<?php echo $index; ?>, +1)"
                                                class="qty-btn">
                                                +
                                            </button>
                                        </div>

                                    </div>

                                    <!-- REMOVE BUTTON -->
                                    <div class="cart-item-actions">
                                        <button type="button"
                                            class="remove-btn"
                                            onclick="removeItem(<?php echo $index; ?>)">
                                            <i class="fa-solid fa-trash"></i> Remove
                                        </button>
                                    </div>

                                </div>

                                <!-- Hidden inputs for order -->
                                <input type="hidden" name="nameItem" value="<?php echo htmlspecialchars($item['name']); ?>">
                                <input type="hidden" name="priceItem" value="<?php echo $item['price']; ?>">
                                <input type="hidden" name="quantityItem" value="<?php echo $item['quantity']; ?>">

                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <!-- ORDER SUMMARY -->
                    <?php if (!empty($_SESSION['cart'])): ?>
                        <div class="cart-summary">
                            <h2>Order Summary</h2>

                            <!-- PAYMENT PREVIEW -->
                            <div class="payment-method-display" id="paymentMethodDisplay" style="display:none;">
                                <h3>Selected Payment Method</h3>
                                <div class="payment-image-container">
                                    <img id="selectedPaymentImage" src="" alt="">
                                    <p id="selectedPaymentName"></p>
                                </div>
                            </div>

                            <div class="summary-row total">
                                <span>Total:</span>
                                <span name="totalItem">₱<?php echo number_format($total, 2); ?></span>
                            </div>

                            <!-- CUSTOMER INPUTS -->
                            <div class="customer-info-section">
                                <h3>Customer Information</h3>

                                <label>Full Name</label>
                                <input type="text" id="customerName" name="customerName" required>

                                <label>Reference Number</label>
                                <input type="text" id="referenceNum" name="referenceNum" required>

                                <label>Pick Up Date</label>
                                <input type="date" id="orderDate" name="orderDate" required min="<?php echo date('Y-m-d'); ?>">

                                <label>Pick Up Time</label>
                                <select name="pickupTime" required>
                                    <option value="">Choose pick up time...</option>
                                    <option value="13:00">1:00 PM</option>
                                    <option value="14:00">2:00 PM</option>
                                    <option value="15:00">3:00 PM</option>
                                    <option value="16:00">4:00 PM</option>
                                    <option value="17:00">5:00 PM</option>
                                    <option value="18:00">6:00 PM</option>
                                    <option value="19:00">7:00 PM</option>
                                    <option value="20:00">8:00 PM</option>
                                    <option value="21:00">9:00 PM</option>
                                    <option value="22:00">10:00 PM</option>
                                    <option value="23:00">11:00 PM</option>
                                    <option value="00:00">12:00 AM</option>
                                    <option value="01:00">1:00 AM</option>
                                </select>
                            </div>

                            <!-- PAYMENT METHOD -->
                            <h3>Payment Method</h3>
                            <div class="payment-method-options">
                                <label class="payment-radio-option">
                                    <input type="radio" name="paymentMethod" value="gcash" data-image="images/qrcode.png" data-name="GCash" checked>
                                    <div class="radio-content">
                                        <i class="fa-brands fa-google-pay"></i>
                                        <span>GCash</span>
                                    </div>
                                </label>

                                <label class="payment-radio-option">
                                    <input type="radio" name="paymentMethod" value="maya" data-image="images/maya.jpeg" data-name="Maya">
                                    <div class="radio-content">
                                        <i class="fa-solid fa-wallet"></i>
                                        <span>Maya</span>
                                    </div>
                                </label>

                                <label class="payment-radio-option">
                                    <input type="radio" name="paymentMethod" value="bpi" data-image="images/bpi.png" data-name="BPI Transfer">
                                    <div class="radio-content">
                                        <i class="fa-solid fa-building-columns"></i>
                                        <span>BPI</span>
                                    </div>
                                </label>
                            </div>

                            <button type="button" class="checkout-btn" onclick="placeOrder(event)">Place Order</button>

                            <!-- <button class="checkout-btn" type="button" onclick="continueToBooking()" style="background: #8B4513; margin-top: 10px;">
                                Continue to Booking
                            </button> -->

                            <button class="continue-shopping" type="button" onclick="window.location.href='special-menu.php'">
                                Continue Shopping
                            </button>
                        </div>
                    <?php endif; ?>
                </form>

                <script>
                    // Store cart data in JavaScript
                    let cartItems = <?php echo json_encode($_SESSION['cart']); ?>;

                    // Real-time validation for pickup time based on selected date
                    function validatePickupTime() {
                        const dateInput = document.querySelector('input[name="orderDate"]');
                        const timeSelect = document.querySelector('select[name="pickupTime"]');

                        if (!dateInput || !timeSelect) return;

                        const selectedDateValue = dateInput.value;
                        if (!selectedDateValue) {
                            // If no date selected, enable all times
                            Array.from(timeSelect.options).forEach(option => option.disabled = false);
                            return;
                        }

                        const selectedDate = new Date(selectedDateValue + 'T00:00:00');
                        const now = new Date();

                        // For each option, construct a full DateTime for the selected date + option time
                        Array.from(timeSelect.options).forEach(option => {
                            if (!option.value) {
                                option.disabled = false; // placeholder option
                                return;
                            }

                            // option.value is like "13:00"
                            const [hh, mm] = option.value.split(':').map(Number);

                            // Build option datetime on the selected date
                            const optionDateTime = new Date(selectedDate);
                            optionDateTime.setHours(hh, mm || 0, 0, 0);

                            // Compare with now. If optionDateTime is in the past relative to now, disable it.
                            if (optionDateTime.getTime() <= now.getTime()) {
                                option.disabled = true;
                            } else {
                                option.disabled = false;
                            }
                        });

                        // If currently selected time is now disabled, clear it
                        const currentValue = timeSelect.value;
                        if (currentValue) {
                            const [sh, sm] = currentValue.split(':').map(Number);
                            const selectedOptionDT = new Date(selectedDate);
                            selectedOptionDT.setHours(sh, sm || 0, 0, 0);
                            if (selectedOptionDT.getTime() <= now.getTime()) {
                                timeSelect.value = '';
                            }
                        }
                    }

                    // Initialize time validation on page load and date change
                    document.addEventListener('DOMContentLoaded', function() {
                        const dateInput = document.querySelector('input[name="orderDate"]');
                        const timeSelect = document.querySelector('select[name="pickupTime"]');

                        if (dateInput) {
                            dateInput.addEventListener('change', validatePickupTime);
                        }

                        // Also run validation on load (e.g., if date is prefilled)
                        validatePickupTime();

                        // Run validation if user opens the time select
                        if (timeSelect) {
                            timeSelect.addEventListener('focus', validatePickupTime);
                        }
                    });

                    // QUANTITY + / - with auto-remove at quantity 0
                    function changeQuantity(index, change) {
                        const qtyDisplay = document.querySelectorAll('.quantity-display')[index];
                        const minusBtn = document.querySelectorAll('.qty-btn')[index * 2];
                        const hiddenQtyInput = document.querySelectorAll('input[name="quantityItem[]"]')[index];

                        if (!qtyDisplay || !cartItems[index]) return;

                        // Calculate new quantity
                        let newQty = cartItems[index].quantity + change;

                        // If quantity becomes 0 or less, remove the item
                        if (newQty <= 0) {
                            removeItem(index);
                            return;
                        }

                        // Update quantity
                        cartItems[index].quantity = newQty;

                        // Update display
                        qtyDisplay.textContent = newQty;

                        // Update hidden input
                        if (hiddenQtyInput) {
                            hiddenQtyInput.value = newQty;
                        }

                        // Disable minus button if quantity is 1
                        if (minusBtn) {
                            minusBtn.disabled = (newQty <= 1);
                        }

                        // Sync quantity to server session
                        syncQuantityToServer(index, newQty);

                        // Recalculate and update total
                        updateCartTotal();
                    }

                    // Sync quantity to server session
                    function syncQuantityToServer(index, quantity) {
                        const formData = new FormData();
                        formData.append('update_quantity', '1');
                        formData.append('item_index', index);
                        formData.append('new_quantity', quantity);

                        fetch('cart.php', {
                            method: 'POST',
                            body: formData
                        }).catch(error => console.error('Sync error:', error));
                    }

                    // Update cart total
                    function updateCartTotal() {
                        let total = 0;
                        cartItems.forEach(item => {
                            total += item.price * item.quantity;
                        });

                        const totalSpan = document.querySelector('.summary-row.total span:last-child');
                        if (totalSpan) {
                            totalSpan.textContent = '₱' + total.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
                        }
                    }

                    // REMOVE ITEM with pure JavaScript (no PHP/session update)
                    function removeItem(index) {


                        // Remove from cart array
                        cartItems.splice(index, 1);

                        // Remove from DOM with animation
                        const cartItemElements = document.querySelectorAll('.cart-item');
                        const itemToRemove = cartItemElements[index];

                        // Remove associated hidden inputs
                        const nameInputs = document.querySelectorAll('input[name="nameItem[]"]');
                        const priceInputs = document.querySelectorAll('input[name="priceItem[]"]');
                        const qtyInputs = document.querySelectorAll('input[name="quantityItem[]"]');

                        if (nameInputs[index]) nameInputs[index].remove();
                        if (priceInputs[index]) priceInputs[index].remove();
                        if (qtyInputs[index]) qtyInputs[index].remove();

                        if (itemToRemove) {
                            itemToRemove.style.transition = 'all 0.3s ease';
                            itemToRemove.style.opacity = '0';
                            itemToRemove.style.transform = 'translateX(-20px)';

                            setTimeout(() => {
                                // Send to server to update session
                                const form = document.getElementById('mainCartForm');
                                const removeInput = document.createElement('input');
                                removeInput.type = 'hidden';
                                removeInput.name = 'remove_item';
                                removeInput.value = '1';

                                const indexInput = document.createElement('input');
                                indexInput.type = 'hidden';
                                indexInput.name = 'item_index';
                                indexInput.value = index;

                                form.appendChild(removeInput);
                                form.appendChild(indexInput);
                                form.submit();
                            }, 300);
                        }
                    } // Initialize minus button states on page load
                    document.addEventListener('DOMContentLoaded', function() {
                        const minusButtons = document.querySelectorAll('.qty-btn');
                        minusButtons.forEach((btn, i) => {
                            if (i % 2 === 0) { // Every even button is a minus button
                                const itemIndex = Math.floor(i / 2);
                                if (cartItems[itemIndex] && cartItems[itemIndex].quantity <= 1) {
                                    btn.disabled = true;
                                }
                            }
                        });
                    }); // PAYMENT METHOD IMAGE PREVIEW
                    document.querySelectorAll("input[name='paymentMethod']").forEach(radio => {
                        radio.addEventListener("change", function() {
                            document.getElementById("paymentMethodDisplay").style.display = "block";
                            document.getElementById("selectedPaymentImage").src = this.dataset.image;
                            document.getElementById("selectedPaymentName").innerText = this.dataset.name;
                        });
                    });
                </script>


            </div>
        </div>
    </div>

    <!-- Footer -->
    <footer class="footer-main">
        <div class="footer-container">
            <div class="footer-grid">
                <div class="footer-brand">
                    <div class="footer-logo-group">
                        <img src="images/logo.png" alt="The Malvar Bat Cave Cafe Logo">
                        <span class="footer-brand-name">The Malvar Bat<br>Cave Cafe</span>
                    </div>
                    <p class="footer-description">
                        The premier late-night study, social, and coffee spot near BatStateU Malvar Campus. Your sanctuary for exceptional brews and warm connections.
                    </p>
                </div>

                <div class="footer-column">
                    <h3 class="footer-heading">Quick Links</h3>
                    <ul class="footer-links">
                        <li><a href="coffee-landing.php">Home</a></li>
                        <li><a href="special-menu.php">Menu</a></li>
                        <li><a href="booking.php">Booking</a></li>
                    </ul>
                </div>

                <div class="footer-column">
                    <h3 class="footer-heading">Information</h3>
                    <ul class="footer-links">
                        <li><a href="#" onclick="openAboutModal(event)">About Us</a></li>
                        <li><a href="#" onclick="openTermsModal(event)">Terms &amp; Conditions</a></li>
                        <li><a href="#" onclick="openFaqModal(event)">FAQs</a></li>
                        <li><a href="#" onclick="openPrivacyModal(event)">Privacy Policy</a></li>
                    </ul>
                </div>

                <div class="footer-column">
                    <h3 class="footer-heading">Contact & Hours</h3>
                    <p class="footer-contact">📍 Malvar, Batangas State University Area</p>
                    <p class="footer-contact">📞 09636996688</p>
                    <p class="footer-contact">📧 info@malvarbatcavecafe.com</p>
                    <p class="footer-contact">⏰ Mon - Sun: 1:00 PM - 1:00 AM</p>
                </div>
            </div>

            <div class="footer-divider"></div>

            <div class="footer-bottom">
                <p class="footer-copyright">
                    © 2025 The Malvar Bat Cave Cafe. All rights reserved.
                </p>

                <div class="footer-social">
                    <a href="https://www.facebook.com/the.malvar.bat.cave.cafe" target="_blank" rel="noopener noreferrer" aria-label="Facebook">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z" />
                        </svg>
                    </a>
                    <a href="https://www.instagram.com/themalvarbatcavecafe?utm_source=ig_web_button_share_sheet&igsh=ZDNlZDc0MzIxNw==" target="_blank aria-label=" Instagram">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zm0-2.163c-3.259 0-3.667.014-4.947.072-4.358.2-6.78 2.618-6.98 6.98-.059 1.281-.073 1.689-.073 4.948 0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98 1.281.058 1.689.072 4.948.072 3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98-1.281-.059-1.69-.073-4.949-.073zm0 5.838c-3.403 0-6.162 2.759-6.162 6.162s2.759 6.163 6.162 6.163 6.162-2.759 6.162-6.163c0-3.403-2.759-6.162-6.162-6.162zm0 10.162c-2.209 0-4-1.79-4-4 0-2.209 1.791-4 4-4s4 1.791 4 4c0 2.21-1.791 4-4 4zm6.406-11.845c-.796 0-1.441.645-1.441 1.44s.645 1.44 1.441 1.44c.795 0 1.439-.645 1.439-1.44s-.644-1.44-1.439-1.44z" />
                        </svg>
                    </a>
                    <a href="https://www.tiktok.com/@themalvarbatcavecafe?is_from_webapp=1&sender_device=pc" target="_blank aria-label=" TikTok">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M19.59 6.69a4.83 4.83 0 01-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 01-5.2 1.74 2.89 2.89 0 012.31-4.64 2.93 2.93 0 01.88.13V9.4a6.84 6.84 0 00-1-.05A6.33 6.33 0 005 20.1a6.34 6.34 0 0010.86-4.43v-7a8.16 8.16 0 004.77 1.52v-3.4a4.85 4.85 0 01-1-.1z" />
                        </svg>
                    </a>
                </div>
            </div>
        </div>
    </footer>

    <!-- Payment Success Modal -->
    <div class="payment-success-modal" id="paymentSuccessModal">
        <div class="payment-success-content">
            <div class="payment-success-icon">
                <i class="fa-solid fa-check"></i>
            </div>
            <h2>Payment successful</h2>
            <p>Your Order has been confirmed</p>
        </div>
    </div>

    <!-- Success Modal for Order -->
    <div class="success-modal" id="orderSuccessModal">
        <div class="modal-content">
            <div class="success-icon">
                <i class="fa-solid fa-circle-check"></i>
            </div>
            <h2>Order Placed Successfully!</h2>
            <p>Thank you for your order. Your order has been confirmed.</p>
            <div class="order-details" id="orderDetailsDisplay"></div>
            <button class="btn-download" onclick="downloadReceipt()">
                <i class="fa-solid fa-download"></i> Download Receipt
            </button>
            <button class="btn-close" onclick="closeOrderModal()">Close</button>
        </div>
    </div>

    <!-- Receipt Modal -->
    <div class="receipt-modal" id="receiptModal" style="display: none;">
        <div class="receipt-modal-content">
            <div class="receipt-header">
                <img src="images/icon.png" alt="Logo" class="receipt-logo">
                <h1>The Malvar Bat Cave Café</h1>
                <p>Malvar, Batangas State University Area</p>
                <p>📞 09636996688 | 📧 info@malvarbatcavecafe.com</p>
                <p>⏰ Mon - Sun: 1:00 PM - 1:00 AM</p>
            </div>

            <div class="receipt-divider"></div>

            <div class="receipt-body" id="receiptBody">
                <!-- Content will be dynamically inserted -->
            </div>

            <div class="receipt-footer">
                <p>Thank you for choosing The Malvar Bat Cave Café!</p>
                <p>Your sanctuary for exceptional brews and warm connections.</p>
            </div>

            <div class="receipt-actions">
                <button class="btn-print" onclick="printReceipt()">
                    <i class="fa-solid fa-print"></i> Print Receipt
                </button>
                <button class="btn-close" onclick="closeReceiptModal()">Close</button>
            </div>
        </div>
    </div>

    <!-- About Us Modal -->
    <div id="aboutModal" class="info-modal">
        <div class="info-modal-content about-modal-content">
            <button class="info-modal-close" onclick="closeAboutModal()">&times;</button>
            <div class="info-modal-header">
                <img src="images/icon.png" alt="Logo" class="info-modal-logo">
                <h2>About The Malvar Bat Cave Cafe</h2>
                <p>Discover the story behind our late-night sanctuary for the BatStateU community.</p>
            </div>
            <div class="info-modal-body about-modal-body">
                <p>
                    Welcome to The Malvar Bat Cave Café, your cozy hideout brewed for comfort, creativity, and connection.
                    Inspired by the unique charm of the Bat Cave name, our café blends warm ambiance, specialty coffee, and
                    a touch of mystery—creating a space where everyone feels at home.
                </p>
                <p>
                    Established near the Batangas State University - Malvar Campus, The Malvar Bat Cave Cafe was born
                    from a passion for exceptional coffee and a desire to provide a safe, inspiring space for students,
                    night owls, and creatives. Our mission centers on delivering comforting brews, hearty bites, and an
                    ambiance that encourages focus, collaboration, and genuine connection.
                </p>
                <p>
                    We serve premium specialty coffee, handcrafted with care using high-quality beans and perfected by
                    passionate baristas. From signature blends to ice-cold refreshers, every sip is made to elevate your
                    day. Pair it with our pastries and treats for the full Bat Cave experience. Beyond serving drinks, we
                    foster a supportive environment with thoughtful amenities: reliable Wi-Fi, reservation-ready study
                    pods, extended operating hours, and baristas who remember your favorite order.
                </p>
                <p>
                    Our story began with a simple vision: to build a relaxing haven where every guest can enjoy great
                    coffee, good conversations, and peaceful moments. Whether you’re studying, chilling with friends, or
                    taking a break from the noise, The Malvar Bat Cave Café is your perfect spot. We are proud to be
                    locally owned, sourcing beans and ingredients from trusted Philippine partners to support regional
                    farmers and artisans. Every visit contributes to a community that uplifts students and entrepreneurs
                    alike.
                </p>
                <p>
                    Whether you are gearing up for exams, hosting a late-night meetup, or simply craving comfort in a cup,
                    the Bat Cave is always ready to welcome you home. Thank you for being part of our growing community.
                    Sit back, breathe, and savor the moment at The Malvar Bat Cave Café.
                </p>
            </div>
        </div>
    </div>

    <!-- Terms & Conditions Modal -->
    <div id="termsModal" class="info-modal">
        <div class="info-modal-content terms-modal-content">
            <button class="info-modal-close" onclick="closeTermsModal()">&times;</button>
            <div class="info-modal-header">
                <img src="images/icon.png" alt="Logo" class="info-modal-logo">
                <h2>Terms &amp; Conditions</h2>
                <p>Please review the terms and conditions for using The Malvar Bat Cave Cafe services.</p>
            </div>
            <div class="info-modal-body terms-modal-body">
                <p class="terms-last-updated"><strong>Last Updated:</strong> November 18, 2025</p>

                <h3>1. Refunds</h3>
                <p>
                    Refunds are only accepted when there are verified issues with the event, food, drinks, or beverages provided.
                    Refund requests outside of these reasons will not be honored..
                </p>

                <h3>2. Online Pick-Up Orders</h3>
                <p>
                    Online orders are strictly for pick-up at the cafe. Orders are confirmed once all required details are
                    submitted and validated. Please arrive on time—items cannot be held indefinitely. Prices and
                    availability may change without notice, and we reserve the right to cancel or modify orders if items
                    are unavailable or if errors are discovered.
                </p>

                <h3>3. Room Bookings</h3>
                <p>
                    All rooms must be booked in advance through our website form. Confirmations depend on availability,
                    and reservations are held only for a limited grace period from the scheduled time. Late arrivals may
                    result in released slots during peak demand. Cancellations are not allowed, but rescheduling must follow the booking
                    policy shown at reservation time, and guests are responsible for any damages or excessive mess during
                    their stay.
                </p>

                <h3>4. Payments</h3>
                <p>
                    Payments may be required online for pick-up orders or collected in person for room bookings. You agree
                    to provide valid payment information and settle balances promptly. Proofs of payment must be
                    verifiable, and The Malvar Bat Cave Cafe is not liable for processing errors caused by third-party
                    payment systems.
                </p>

                <h3>5. Safety &amp; Conduct</h3>
                <p>
                    We expect all guests to maintain a respectful, quiet environment that supports studying and social
                    connection. Misbehavior, disruptive conduct, damage to property, or violations of cafe policies may
                    lead to denied service, cancelled bookings, or removal from the premises.
                </p>

                <h3>6. Privacy</h3>
                <p>
                    We value your privacy. Personal information (name, contact details, booking/order information) is used
                    solely to process pick-up orders and room reservations, to communicate updates about your requests, and
                    to improve the overall guest experience. We do not sell or share your data without consent, except as
                    required by law.
                </p>

                <h3>7. Liability</h3>
                <p>
                    Use of our website and services is at your own risk. The Malvar Bat Cave Cafe is not responsible for
                    personal injury, loss, or damage to belongings while on the premises, nor for delays or cancellations
                    caused by unforeseen circumstances such as power outages or severe weather.
                </p>

                <h3>8. Intellectual Property</h3>
                <p>
                    All logos, images, copy, and design assets on this website belong to The Malvar Bat Cave Cafe. Any
                    unauthorized use, reproduction, or distribution of these materials is strictly prohibited.
                </p>

                <h3>9. Changes to Terms</h3>
                <p>
                    We may update these Terms &amp; Conditions at any time to reflect operational changes or new policies.
                    Continued use of the website and our services constitutes acceptance of the latest version.
                </p>

                <h3>10. Contact Us</h3>
                <p>
                    For questions about bookings, pick-up orders, or these Terms &amp; Conditions, reach out via
                    <strong>Email:</strong> info@malvarbatcavecafe.com,
                    <strong>Phone:</strong> 09636996688, or visit us at Malvar, Batangas State University Area.
                </p>
            </div>
        </div>
    </div>

    <!-- Privacy Policy Modal -->
    <div id="privacyModal" class="info-modal">
        <div class="info-modal-content privacy-modal-content">
            <button class="info-modal-close" onclick="closePrivacyModal()">&times;</button>
            <div class="info-modal-header">
                <img src="images/icon.png" alt="Logo" class="info-modal-logo">
                <h2>Privacy Policy</h2>
                <p>Learn how The Malvar Bat Cave Café safeguards your data.</p>
            </div>
            <div class="info-modal-body privacy-modal-body">
                <div class="privacy-header">
                    <h1>Privacy Policy</h1>
                    <div class="cafe-name">The Malvar Bat Cave Café</div>
                    <div class="privacy-dates">
                        <strong>Effective Date:</strong> January 18, 2025<br>
                        <strong>Last Updated:</strong> January 18, 2025
                    </div>
                </div>
                <div class="privacy-intro">
                    The Malvar Bat Cave Café ("we," "our," or "us") is committed to protecting your privacy. This Privacy
                    Policy explains how we collect, use, store, and protect your personal information when you visit our café,
                    make reservations, order for pickup, or use our services.<br><br>
                    <strong>By accessing our services, you agree to the practices described in this policy.</strong>
                </div>

                <div class="privacy-section">
                    <h2>1. Information We Collect</h2>
                    <p>We collect personal information only when necessary for operations, including:</p>
                    <h3>1.1 Personal Information Provided by You</h3>
                    <ul>
                        <li>Full Name</li>
                        <li>Contact Number</li>
                        <li>Email Address</li>
                        <li>Reservation Details (event or study slot)</li>
                        <li>Order Details for Pickup</li>
                        <li>Number of participants for events</li>
                        <li>Preferred time and date</li>
                    </ul>
                    <h3>1.2 Automatically Collected Information</h3>
                    <p>When you visit our website or reservation page:</p>
                    <ul>
                        <li>IP Address</li>
                        <li>Browser type</li>
                        <li>Device information</li>
                        <li>Pages viewed</li>
                    </ul>
                </div>

                <div class="privacy-section">
                    <h2>2. How We Use Your Information</h2>
                    <p>We use your data to provide and improve our services, including:</p>
                    <ul>
                        <li>Managing event reservations</li>
                        <li>Managing study area slots</li>
                        <li>Handling pickup orders</li>
                        <li>Confirming and updating your reservation status</li>
                        <li>Communicating important announcements or changes</li>
                        <li>Improving customer experience</li>
                        <li>Maintaining security and preventing misuse</li>
                    </ul>
                </div>

                <div class="privacy-section">
                    <h2>3. Event &amp; Study Reservations Policy</h2>
                    <div class="highlight-box">
                        <h3>3.1 Event Reservation Capacity Rule</h3>
                        <ul>
                            <li>Event reservations are allowed only until the first <strong>20 persons</strong> are confirmed.</li>
                            <li>Once 20 participants are reached, no additional reservations will be accepted until the ongoing event has finished.</li>
                        </ul>
                    </div>
                    <div class="highlight-box">
                        <h3>3.2 Study Area Reservation Rule</h3>
                        <ul>
                            <li>Study slots are available as long as the 20-person limit is not yet reached.</li>
                            <li>A real-time update will indicate whether slots remain open.</li>
                        </ul>
                    </div>
                    <h3>3.3 Reservation Verification</h3>
                    <p>We may contact you to:</p>
                    <ul>
                        <li>Confirm your reservation</li>
                        <li>Verify event size</li>
                        <li>Update you about slot availability</li>
                    </ul>
                </div>

                <div class="privacy-section">
                    <h2>4. Order for Pickup (No Dine-In)</h2>
                    <p>When you place an order for pickup, we use your information to:</p>
                    <ul>
                        <li>Prepare your order</li>
                        <li>Notify you when it's ready</li>
                        <li>Verify identity upon pickup</li>
                    </ul>
                </div>

                <div class="privacy-section">
                    <h2>5. Operating Hours</h2>
                    <div class="highlight-box">
                        <p><strong>The Malvar Bat Cave Café is open from:</strong></p>
                        <p class="hours-highlight">⏰ 1:00 PM to 1:00 AM</p>
                        <p>Any data collected outside these hours (e.g., online reservations) will be processed during operational times.</p>
                    </div>
                </div>

                <div class="privacy-section">
                    <h2>6. Data Storage &amp; Security</h2>
                    <p>We take appropriate measures to protect your personal information, including:</p>
                    <ul>
                        <li>Secure digital storage</li>
                        <li>Limited access to authorized staff</li>
                        <li>Encryption where applicable</li>
                    </ul>
                    <p><strong>We do not sell, rent, or share your personal data with third parties except when required by law.</strong></p>
                </div>

                <div class="privacy-section">
                    <h2>7. Your Rights</h2>
                    <p>You may:</p>
                    <ul>
                        <li>Request to view the information we hold about you</li>
                        <li>Ask for corrections to inaccurate data</li>
                        <li>Request deletion of your personal information (unless required for recordkeeping)</li>
                    </ul>
                    <p>Contact details are provided below.</p>
                </div>

                <div class="privacy-section">
                    <h2>8. Retention of Information</h2>
                    <p>We keep your data only as long as necessary for:</p>
                    <ul>
                        <li>Reservation and event records</li>
                        <li>Order fulfillment</li>
                        <li>Legal or business requirements</li>
                    </ul>
                </div>

                <div class="privacy-section">
                    <h2>9. Minors' Privacy</h2>
                    <p>We do not knowingly collect personal information from individuals under 18 without parental or guardian consent.</p>
                </div>

                <div class="privacy-section">
                    <h2>10. Changes to This Privacy Policy</h2>
                    <p>We may update this policy at any time. Any changes will be posted with a new "Last Updated" date.</p>
                </div>

                <div class="contact-box">
                    <h2>11. Contact Us</h2>
                    <p>For questions, concerns, or requests regarding your data, contact us:</p>
                    <p><strong>The Malvar Bat Cave Café</strong></p>
                    <p>📍 Malvar, Batangas State University Area</p>
                    <p>📞 09636996688</p>
                    <p>📧 info@malvarbatcavecafe.com</p>
                </div>
            </div>
        </div>
    </div>
    <!-- 
    <div id="faqModal" class="login-modal">
        <div class="login-modal-content faq-modal-content">
            <button class="login-modal-close" onclick="closeFaqModal()">&times;</button>

            <div class="login-modal-header">
                <img src="images/logoo.png" alt="Logo" class="login-modal-logo">
                <h2>frequently asked questions</h2>
                <p>The Malvar Bat Cave Café</p>
            </div>

            <div class="login-modal-body faq-modal-body">

                <div class="privacy-intro">
                    Got questions? We have answers! Here is everything you need to know about our reservations, hours, and policies.
                </div>

                <div class="faq-container">

                    <div class="faq-item">
                        <button class="faq-question">
                            <span>What are your operating hours?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>We are open daily from <strong>1:00 PM to 1:00 AM</strong>. Please note that online inquiries made outside these hours will be processed once we open.</p>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question">
                            <span>Do you accept walk-ins?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>We prioritize reservations for our Study Area and Events due to our limited capacity. We recommend booking a slot online to maximize your experience.</p>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question">
                            <span>How do the Study & Event slots work?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>We have a strict capacity rule:</p>
                            <ul>
                                <li><strong>Events:</strong> Reservations are accepted until the first 20 confirmed persons are reached.</li>
                                <li><strong>Study Area:</strong> Slots are available as long as the 20-person limit has not been reached.</li>
                            </ul>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question">
                            <span>Is there a Dine-In option?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>Currently, we operate mainly on an <strong>Order for Pickup</strong> basis for food orders. However, customers with reserved Study or Event slots may utilize the space.</p>
                        </div>
                    </div>

                    <div class="faq-item">
                        <button class="faq-question">
                            <span>Where are you located?</span>
                            <span class="faq-icon">+</span>
                        </button>
                        <div class="faq-answer">
                            <p>We are located at Malvar, specifically in the Batangas State University Area.</p>
                        </div>
                    </div>

                </div>

                <div class="contact-box">
                    <h2>Still have questions?</h2>
                    <p>📞 09636996688</p>
                    <p>📧 info@malvarbatcavecafe.com</p>
                </div>

            </div>
        </div>
    </div> -->
    <script>
        function displayFileName() {
            const input = document.getElementById("proofOfPayment");
            const fileNameDiv = document.getElementById("fileName");
            const submitBtn = document.getElementById("submitPaymentBtn");

            if (input.files.length > 0) {
                fileNameDiv.textContent = input.files[0].name;
                submitBtn.disabled = false;
            } else {
                fileNameDiv.textContent = "No file chosen";
                submitBtn.disabled = true;
            }
        }
    </script>




    <style>
        /* Ensure scrolling like Privacy/Terms modals */
        .faq-modal-content {
            max-height: 80vh;
            overflow-y: auto;
            max-width: 600px;
            /* Slightly narrower for better reading */
            width: 95%;
        }

        .faq-container {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-bottom: 20px;
        }

        .faq-item {
            border: 1px solid #E5D4B5;
            border-radius: 12px;
            overflow: hidden;
            background: #FAF3E0;
            /* Matches your highlight-box color */
            transition: all 0.3s ease;
        }

        .faq-question {
            width: 100%;
            padding: 15px 20px;
            text-align: left;
            background: none;
            border: none;
            outline: none;
            display: flex;
            justify-content: space-between;
            align-items: center;
            cursor: pointer;
            font-family: inherit;
            font-size: 16px;
            font-weight: 600;
            color: #6F4E37;
            transition: background 0.3s;
        }

        .faq-question:hover {
            background-color: rgba(201, 150, 76, 0.1);
        }

        .faq-icon {
            font-size: 20px;
            font-weight: bold;
            color: #C9964C;
            transition: transform 0.3s ease;
        }

        /* Active state styling */
        .faq-item.active {
            border-color: #C9964C;
            box-shadow: 0 4px 12px rgba(111, 78, 55, 0.1);
        }

        .faq-item.active .faq-icon {
            transform: rotate(45deg);
            /* Turns + into x */
        }

        .faq-answer {
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.3s ease-out;
            background: #FFF;
        }

        .faq-answer p,
        .faq-answer ul {
            padding: 15px 20px;
            margin: 0;
            font-size: 14px;
            color: #4A3728;
            line-height: 1.6;
            border-top: 1px solid #E5D4B5;
        }

        .faq-answer ul {
            padding-left: 40px;
            /* Indent lists in answers */
        }

        /* --- Dark Mode Overrides for FAQ --- */
        body.dark-mode .faq-item {
            background: #2F2015;
            border-color: #5A3E24;
        }

        body.dark-mode .faq-question {
            color: #FAF3E0;
        }

        body.dark-mode .faq-question:hover {
            background-color: rgba(201, 150, 76, 0.1);
        }

        body.dark-mode .faq-answer {
            background: #2B1A12;
            /* Match modal background */
        }

        body.dark-mode .faq-answer p,
        body.dark-mode .faq-answer ul {
            color: #D4B896;
            border-top-color: #5A3E24;
        }

        body.dark-mode .faq-item.active {
            border-color: #C9964C;
        }

        .info-modal {
            display: none;
            position: fixed;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            z-index: 10000;
            animation: fadeIn 0.3s;
        }

        .info-modal.active {
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .info-modal-content {
            background: #fff;
            border-radius: 25px;
            max-width: 540px;
            width: 90%;
            padding: 40px;
            position: relative;
            animation: slideUp 0.3s ease;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
        }

        .about-modal-content,
        .terms-modal-content,
        .privacy-modal-content {
            max-height: 80vh;
            overflow-y: auto;
            max-width: 960px;
            width: min(960px, 95vw);
        }

        .info-modal-close {
            position: absolute;
            top: 15px;
            right: 20px;
            font-size: 32px;
            background: none;
            border: none;
            cursor: pointer;
            color: #2b1a12;
            line-height: 1;
            transition: color 0.3s ease;
        }

        .info-modal-close:hover {
            color: #c9964c;
        }

        .info-modal-header {
            text-align: center;
            margin-bottom: 24px;
        }

        .info-modal-logo {
            width: 70px;
            height: 70px;
            margin-bottom: 15px;
        }

        .info-modal-header h2 {
            font-size: 26px;
            color: #2b1a12;
            margin-bottom: 8px;
        }

        .info-modal-header p {
            color: #6f4e37;
            font-size: 14px;
        }

        .info-modal-body {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .about-modal-body p {
            font-size: 14px;
            color: #6f4e37;
            margin-bottom: 10px;
            line-height: 1.6;
        }

        .terms-modal-body h3 {
            margin-top: 16px;
            margin-bottom: 6px;
            font-size: 16px;
            color: #2b1a12;
        }

        .terms-modal-body p {
            font-size: 14px;
            color: #6f4e37;
            margin-bottom: 8px;
            line-height: 1.5;
        }

        .terms-last-updated {
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 10px;
            color: #c9964c;
        }

        .privacy-modal-body {
            color: #2b1a12;
        }

        .privacy-header {
            text-align: center;
            margin-bottom: 20px;
        }

        .privacy-header h1 {
            font-size: 28px;
            margin-bottom: 5px;
        }

        .cafe-name {
            font-weight: 600;
            color: #6f4e37;
        }

        .privacy-dates {
            font-size: 14px;
            color: #6f4e37;
            margin-top: 10px;
            line-height: 1.6;
        }

        .privacy-intro {
            background: #fff7ed;
            border-left: 4px solid #c9964c;
            padding: 15px;
            margin-bottom: 20px;
            font-size: 14px;
            line-height: 1.6;
        }

        .privacy-section {
            margin-bottom: 20px;
        }

        .privacy-section h2 {
            font-size: 18px;
            margin-bottom: 10px;
            color: #2b1a12;
        }

        .privacy-section h3 {
            font-size: 16px;
            margin: 12px 0 8px;
            color: #6f4e37;
        }

        .privacy-section p,
        .privacy-section ul {
            font-size: 14px;
            line-height: 1.5;
            color: #4a3728;
        }

        .privacy-section ul {
            padding-left: 20px;
        }

        .highlight-box {
            background: #faf3e0;
            border: 1px solid #e5d4b5;
            border-radius: 12px;
            padding: 15px;
            margin-bottom: 15px;
        }

        .hours-highlight {
            font-size: 20px;
            font-weight: 600;
            color: #c9964c;
            margin: 15px 0;
        }

        .contact-box {
            background: #fff5e1;
            border: 1px solid #f0d7b4;
            border-radius: 12px;
            padding: 18px;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
            }

            to {
                opacity: 1;
            }
        }

        @keyframes slideUp {
            from {
                transform: translateY(50px);
                opacity: 0;
            }

            to {
                transform: translateY(0);
                opacity: 1;
            }
        }

        body.dark-mode .info-modal-content {
            background: #2b1a12;
        }

        body.dark-mode .info-modal-header h2 {
            color: #faf3e0;
        }

        body.dark-mode .info-modal-header p,
        body.dark-mode .about-modal-body p,
        body.dark-mode .terms-modal-body p {
            color: #d4b896;
        }

        body.dark-mode .terms-modal-body h3 {
            color: #faf3e0;
        }

        body.dark-mode .info-modal-close {
            color: #faf3e0;
        }

        body.dark-mode .terms-last-updated {
            color: #f4d7a1;
        }

        body.dark-mode .privacy-modal-body {
            color: #faf3e0;
        }

        body.dark-mode .privacy-section h2 {
            color: #faf3e0;
        }

        body.dark-mode .privacy-section h3,
        body.dark-mode .privacy-section p,
        body.dark-mode .privacy-section ul,
        body.dark-mode .privacy-dates,
        body.dark-mode .privacy-intro {
            color: #d4b896;
        }

        body.dark-mode .privacy-intro,
        body.dark-mode .highlight-box,
        body.dark-mode .contact-box {
            background: #2f2015;
            border-color: #5a3e24;
        }

        body.dark-mode .hours-highlight {
            color: #f4d7a1;
        }

        /* Customer Info Section in Cart Summary */
        .customer-info-section {
            margin: 20px 0;
            padding: 20px;
            background: #faf3e0;
            border-radius: 15px;
            border: 1px solid #e5d4b5;
        }

        .customer-info-section h3 {
            font-size: 18px;
            color: #2b1a12;
            margin-bottom: 15px;
            font-weight: 600;
        }

        .customer-info-section .form-group {
            margin-bottom: 15px;
        }

        .customer-info-section label {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            font-weight: 600;
            color: #2b1a12;
            margin-bottom: 6px;
        }

        .customer-info-section label i {
            color: #c9964c;
            font-size: 16px;
        }

        .customer-info-section input,
        .customer-info-section select {
            width: 100%;
            padding: 12px 15px;
            border: 2px solid #e5d4b5;
            border-radius: 10px;
            font-size: 14px;
            font-family: inherit;
            transition: all 0.3s ease;
            background: #fff;
            cursor: pointer;
        }

        .customer-info-section input:focus,
        .customer-info-section select:focus {
            outline: none;
            border-color: #c9964c;
            box-shadow: 0 0 0 3px rgba(201, 150, 76, 0.1);
        }

        .customer-info-section input::placeholder {
            color: #999;
        }

        .customer-info-section select {
            appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 12 12'%3E%3Cpath fill='%23c9964c' d='M6 9L1 4h10z'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 15px center;
            padding-right: 40px;
        }

        /* Payment Method Section */
        .payment-method-section {
            margin: 20px 0;
            padding: 20px;
            background: #faf3e0;
            border-radius: 15px;
            border: 1px solid #e5d4b5;
        }

        .payment-method-section h3 {
            font-size: 18px;
            color: #2b1a12;
            margin-bottom: 15px;
            font-weight: 600;
        }

        .payment-method-options {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .payment-radio-option {
            flex: 1;
            min-width: 100px;
            cursor: pointer;
        }

        .payment-radio-option input[type="radio"] {
            display: none;
        }

        .payment-radio-option .radio-content {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
            padding: 15px 10px;
            background: #fff;
            border: 2px solid #e5d4b5;
            border-radius: 12px;
            transition: all 0.3s ease;
        }

        .payment-radio-option .radio-content i {
            font-size: 24px;
            color: #c9964c;
        }

        .payment-radio-option .radio-content span {
            font-size: 14px;
            font-weight: 600;
            color: #2b1a12;
        }

        .payment-radio-option input[type="radio"]:checked+.radio-content {
            background: linear-gradient(135deg, #c9964c 0%, #b58239 100%);
            border-color: #c9964c;
            box-shadow: 0 4px 12px rgba(201, 150, 76, 0.3);
        }

        .payment-radio-option input[type="radio"]:checked+.radio-content i,
        .payment-radio-option input[type="radio"]:checked+.radio-content span {
            color: #fff;
        }

        .payment-radio-option .radio-content:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
        }

        /* Download button style */
        .btn-download {
            background: linear-gradient(135deg, #4caf50 0%, #388e3c 100%);
            color: #fff;
            border: none;
            padding: 12px 35px;
            border-radius: 25px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            margin: 10px 5px;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .btn-download:hover {
            background: linear-gradient(135deg, #388e3c 0%, #2e7d32 100%);
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(76, 175, 80, 0.3);
        }

        .order-details {
            text-align: center;
            margin: 15px 0;
        }

        /* Dark mode styles */
        body.dark-mode .customer-info-section,
        body.dark-mode .payment-method-section {
            background: #2f2015;
            border-color: #5a3e24;
        }

        body.dark-mode .customer-info-section h3,
        body.dark-mode .payment-method-section h3 {
            color: #faf3e0;
        }

        body.dark-mode .customer-info-section label,
        body.dark-mode .payment-radio-option .radio-content span {
            color: #faf3e0;
        }

        body.dark-mode .customer-info-section input,
        body.dark-mode .customer-info-section select {
            background: #2b1a12;
            border-color: #5a3e24;
            color: #faf3e0;
        }

        body.dark-mode .customer-info-section select {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 12 12'%3E%3Cpath fill='%23c9964c' d='M6 9L1 4h10z'/%3E%3C/svg%3E");
        }

        body.dark-mode .customer-info-section input:focus,
        body.dark-mode .customer-info-section select:focus {
            background: #3a2819;
            border-color: #c9964c;
            box-shadow: 0 0 0 3px rgba(201, 150, 76, 0.1);
        }

        body.dark-mode .payment-radio-option .radio-content {
            background: #2b1a12;
            border-color: #5a3e24;
        }

        body.dark-mode .payment-radio-option input[type="radio"]:checked+.radio-content {
            background: linear-gradient(135deg, #c9964c 0%, #b58239 100%);
            border-color: #c9964c;
        }

        /* Payment Method Image Display */
        .payment-method-display {
            padding: 20px;
            background: linear-gradient(135deg, #faf3e0 0%, #fff7ed 100%);
            border-radius: 15px;
            border: 2px solid #c9964c;
            text-align: center;
            box-shadow: 0 4px 12px rgba(201, 150, 76, 0.18);
            animation: slideDown 0.4s ease;
        }

        .payment-method-display h3 {
            font-size: 18px;
            color: #2b1a12;
            margin-bottom: 12px;
            font-weight: 600;
        }

        .payment-image-container {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 12px;
        }

        .payment-image-container img {
            max-width: 100%;
            width: auto;
            max-height: 340px;
            border-radius: 12px;
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.14);
            border: 2px solid #c9964c;
        }

        .payment-image-container p {
            font-size: 15px;
            font-weight: 600;
            color: #6f4e37;
            margin: 0;
        }

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-20px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* Dark mode for payment display */
        body.dark-mode .payment-method-display {
            background: linear-gradient(135deg, #2f2015 0%, #3a2819 100%);
            border-color: #c9964c;
        }

        body.dark-mode .payment-method-display h3 {
            color: #faf3e0;
        }

        body.dark-mode .payment-image-container p {
            color: #d4b896;
        }

        /* Success Modal Styles */
        .success-modal {
            display: none;
            position: fixed;
            z-index: 10000;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            animation: fadeIn 0.3s;
            align-items: center;
            justify-content: center;
        }

        .success-modal.active {
            display: flex;
        }

        .success-modal .modal-content {
            background: #fff;
            border-radius: 20px;
            padding: 50px 40px;
            text-align: center;
            max-width: 400px;
            width: 90%;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            animation: slideUp 0.3s ease;
        }

        .success-icon {
            font-size: 80px;
            color: #4caf50;
            margin-bottom: 20px;
        }

        .success-modal h2 {
            font-size: 24px;
            color: #2b1a12;
            margin: 0 0 15px 0;
            font-weight: 700;
        }

        .success-modal p {
            color: #6f4e37;
            margin: 10px 0;
            font-size: 14px;
            line-height: 1.6;
        }

        .btn-close {
            background: #c9964c;
            color: #fff;
            border: none;
            padding: 12px 35px;
            border-radius: 25px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            margin-top: 20px;
            transition: background 0.3s ease;
        }

        .btn-close:hover {
            background: #b58239;
        }

        body.dark-mode .success-modal .modal-content {
            background: #2b1a12;
        }

        body.dark-mode .success-modal h2 {
            color: #faf3e0;
        }

        body.dark-mode .success-modal p {
            color: #d4b896;
        }

        /* Receipt Modal Styles */
        .receipt-modal {
            display: none;
            position: fixed;
            z-index: 10002;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.8);
            align-items: center;
            justify-content: center;
            animation: fadeIn 0.3s;
        }

        .receipt-modal.active {
            display: flex !important;
        }

        .receipt-modal-content {
            background: #fff;
            border-radius: 10px;
            max-width: 600px;
            width: 90%;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            animation: slideUp 0.3s ease;
        }

        .receipt-header {
            text-align: center;
            padding: 30px 20px;
            border-bottom: 2px dashed #d4b896;
        }

        .receipt-logo {
            width: 80px;
            height: 80px;
            margin-bottom: 15px;
        }

        .receipt-header h1 {
            font-size: 24px;
            color: #2b1a12;
            margin: 10px 0;
        }

        .receipt-header p {
            font-size: 12px;
            color: #6f4e37;
            margin: 3px 0;
        }

        .receipt-divider {
            height: 2px;
            background: linear-gradient(to right, transparent, #d4b896, transparent);
            margin: 0;
        }

        .receipt-body {
            padding: 30px;
        }

        .receipt-section {
            margin-bottom: 25px;
        }

        .receipt-section h3 {
            font-size: 16px;
            color: #2b1a12;
            border-bottom: 1px solid #e5e5e5;
            padding-bottom: 8px;
            margin-bottom: 12px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .receipt-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            font-size: 14px;
            color: #333;
        }

        .receipt-row.highlight {
            background: #faf3e0;
            padding: 12px;
            border-radius: 5px;
            font-weight: 600;
            color: #2b1a12;
        }

        .receipt-items-table {
            width: 100%;
            border-collapse: collapse;
            margin: 15px 0;
        }

        .receipt-items-table th {
            background: #f5f5f5;
            padding: 10px;
            text-align: left;
            font-size: 12px;
            color: #666;
            border-bottom: 2px solid #d4b896;
        }

        .receipt-items-table td {
            padding: 10px;
            border-bottom: 1px solid #eee;
            font-size: 13px;
        }

        .receipt-total {
            background: #2b1a12;
            color: white;
            padding: 15px 20px;
            border-radius: 8px;
            margin-top: 20px;
        }

        .receipt-total-row {
            display: flex;
            justify-content: space-between;
            padding: 5px 0;
        }

        .receipt-total-row.grand {
            font-size: 20px;
            font-weight: 700;
            border-top: 2px solid rgba(255, 255, 255, 0.3);
            padding-top: 10px;
            margin-top: 10px;
        }

        .receipt-footer {
            text-align: center;
            padding: 20px;
            background: #faf3e0;
            border-top: 2px dashed #d4b896;
        }

        .receipt-footer p {
            margin: 5px 0;
            font-size: 13px;
            color: #6f4e37;
        }

        .receipt-actions {
            display: flex;
            gap: 10px;
            padding: 20px;
            justify-content: center;
        }

        .btn-print {
            background: #2b1a12;
            color: white;
            border: none;
            padding: 12px 30px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-print:hover {
            background: #1a0f08;
            transform: translateY(-2px);
        }

        /* Print styles */
        @media print {
            body * {
                visibility: hidden;
            }

            .receipt-modal-content,
            .receipt-modal-content * {
                visibility: visible;
            }

            .receipt-modal-content {
                position: absolute;
                left: 0;
                top: 0;
                width: 100%;
                max-width: 100%;
                box-shadow: none;
                border-radius: 0;
            }

            .receipt-actions {
                display: none;
            }
        }

        /* Dark mode for receipt */
        body.dark-mode .receipt-modal-content {
            background: #2b1a12;
        }

        body.dark-mode .receipt-header h1,
        body.dark-mode .receipt-section h3 {
            color: #faf3e0;
        }

        body.dark-mode .receipt-header p,
        body.dark-mode .receipt-row,
        body.dark-mode .receipt-items-table td {
            color: #d4b896;
        }

        body.dark-mode .receipt-row.highlight {
            background: #2f2015;
            color: #faf3e0;
        }

        body.dark-mode .receipt-items-table th {
            background: #2f2015;
            color: #d4b896;
        }

        body.dark-mode .receipt-footer {
            background: #2f2015;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
            }

            to {
                opacity: 1;
            }
        }

        @keyframes slideUp {
            from {
                transform: translateY(50px);
                opacity: 0;
            }

            to {
                transform: translateY(0);
                opacity: 1;
            }
        }

        /* Payment Success Modal Styles */
        .payment-success-modal {
            display: none;
            position: fixed;
            z-index: 10002;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            animation: fadeIn 0.3s;
            align-items: center;
            justify-content: center;
        }

        .payment-success-modal.active {
            display: flex;
        }

        .payment-success-content {
            background: #fff;
            border-radius: 20px;
            padding: 50px 40px;
            text-align: center;
            max-width: 400px;
            width: 90%;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            animation: slideUp 0.3s ease;
        }

        .payment-success-icon {
            width: 100px;
            height: 100px;
            background: #4caf50;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 25px;
            animation: scaleIn 0.4s ease;
        }

        .payment-success-icon i {
            font-size: 50px;
            color: white;
        }

        .payment-success-content h2 {
            font-size: 24px;
            color: #333;
            margin: 0 0 15px 0;
            font-weight: 600;
        }

        .payment-success-content p {
            font-size: 14px;
            color: #666;
            margin: 0;
        }

        @keyframes scaleIn {
            from {
                transform: scale(0);
            }

            to {
                transform: scale(1);
            }
        }

        /* Dark mode for payment success */
        body.dark-mode .payment-success-content {
            background: #2b1a12;
        }

        body.dark-mode .payment-success-content h2 {
            color: #faf3e0;
        }

        body.dark-mode .payment-success-content p {
            color: #d4b896;
        }

        /* Payment Success Modal Styles */
        .payment-success-modal {
            display: none;
            position: fixed;
            z-index: 10002;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            animation: fadeIn 0.3s;
            align-items: center;
            justify-content: center;
        }

        .payment-success-modal.active {
            display: flex;
        }

        .payment-success-content {
            background: #fff;
            border-radius: 20px;
            padding: 50px 40px;
            text-align: center;
            max-width: 400px;
            width: 90%;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            animation: slideUp 0.3s ease;
        }

        .payment-success-icon {
            width: 100px;
            height: 100px;
            background: #4caf50;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 25px;
            animation: scaleIn 0.4s ease;
        }

        .payment-success-icon i {
            font-size: 50px;
            color: white;
        }

        .payment-success-content h2 {
            font-size: 24px;
            color: #333;
            margin: 0 0 15px 0;
            font-weight: 600;
        }

        .payment-success-content p {
            font-size: 14px;
            color: #666;
            margin: 0;
        }

        @keyframes scaleIn {
            from {
                transform: scale(0);
            }

            to {
                transform: scale(1);
            }
        }

        /* Dark mode for payment success */
        body.dark-mode .payment-success-content {
            background: #2b1a12;
        }

        body.dark-mode .payment-success-content h2 {
            color: #faf3e0;
        }

        body.dark-mode .payment-success-content p {
            color: #d4b896;
        }

        /* Payment Success Modal Styles */
        .payment-success-modal {
            display: none;
            position: fixed;
            z-index: 10002;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            animation: fadeIn 0.3s;
            align-items: center;
            justify-content: center;
        }

        .payment-success-modal.active {
            display: flex;
        }

        .payment-success-content {
            background: #fff;
            border-radius: 20px;
            padding: 50px 40px;
            text-align: center;
            max-width: 400px;
            width: 90%;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            animation: slideUp 0.3s ease;
        }

        .payment-success-icon {
            width: 100px;
            height: 100px;
            background: #4caf50;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 25px;
            animation: scaleIn 0.4s ease;
        }

        .payment-success-icon i {
            font-size: 50px;
            color: white;
        }

        .payment-success-content h2 {
            font-size: 24px;
            color: #333;
            margin: 0 0 15px 0;
            font-weight: 600;
        }

        .payment-success-content p {
            font-size: 14px;
            color: #666;
            margin: 0;
        }

        @keyframes scaleIn {
            from {
                transform: scale(0);
            }

            to {
                transform: scale(1);
            }
        }

        /* Dark mode for payment success */
        body.dark-mode .payment-success-content {
            background: #2b1a12;
        }

        body.dark-mode .payment-success-content h2 {
            color: #faf3e0;
        }

        body.dark-mode .payment-success-content p {
            color: #d4b896;
        }

        /* Payment Method Modal Styles */
        .payment-method-modal {
            display: none;
            position: fixed;
            z-index: 10001;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
            animation: fadeIn 0.3s;
            align-items: center;
            justify-content: center;
        }

        .payment-method-modal.active {
            display: flex;
        }

        .payment-method-modal-content {
            background: #fff;
            border-radius: 20px;
            padding: 40px;
            text-align: center;
            max-width: 500px;
            width: 90%;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            animation: slideUp 0.3s ease;
        }

        .modal-header {
            margin-bottom: 30px;
        }

        .modal-header h2 {
            font-size: 26px;
            color: #2b1a12;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .modal-header p {
            color: #6f4e37;
            font-size: 14px;
        }

        .modal-close {
            position: absolute;
            top: 15px;
            right: 20px;
            font-size: 32px;
            background: none;
            border: none;
            cursor: pointer;
            color: #2b1a12;
            line-height: 1;
            transition: color 0.3s ease;
        }

        .modal-close:hover {
            color: #c9964c;
        }

        .payment-methods {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .payment-method-btn {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 18px;
            border: 2px solid #e5d4b5;
            border-radius: 12px;
            background: #faf3e0;
            cursor: pointer;
            transition: all 0.3s ease;
            font-family: inherit;
            text-align: left;
        }

        .payment-method-btn:hover {
            border-color: #c9964c;
            background: #fff5e1;
            transform: translateX(5px);
        }

        .payment-method-btn:active {
            transform: translateX(5px) scale(0.98);
        }

        .payment-method-icon {
            font-size: 32px;
            color: #c9964c;
            min-width: 50px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .payment-method-info {
            flex: 1;
            text-align: left;
        }

        .payment-method-info h3 {
            font-size: 16px;
            color: #2b1a12;
            margin: 0;
            font-weight: 700;
        }

        .payment-method-info p {
            font-size: 13px;
            color: #6f4e37;
            margin: 4px 0 0 0;
        }

        .payment-method-btn .fa-chevron-right {
            color: #c9964c;
            font-size: 16px;
        }

        /* Dark Mode Styles */
        body.dark-mode .payment-method-modal-content {
            background: #2b1a12;
        }

        body.dark-mode .modal-header h2 {
            color: #faf3e0;
        }

        body.dark-mode .modal-header p {
            color: #d4b896;
        }

        body.dark-mode .modal-close {
            color: #faf3e0;
        }

        body.dark-mode .payment-method-btn {
            background: #2f2015;
            border-color: #5a3e24;
        }

        body.dark-mode .payment-method-btn:hover {
            background: #3d2a1a;
            border-color: #f4d7a1;
        }

        body.dark-mode .payment-method-info h3 {
            color: #faf3e0;
        }

        body.dark-mode .payment-method-info p {
            color: #d4b896;
        }

        /* Responsive Design */
        @media (max-width: 480px) {
            .payment-method-modal-content {
                padding: 30px 20px;
                border-radius: 15px;
            }

            .modal-header h2 {
                font-size: 22px;
            }

            .payment-method-btn {
                padding: 15px;
            }

            .payment-method-icon {
                font-size: 28px;
                min-width: 45px;
            }

            .payment-method-info h3 {
                font-size: 15px;
            }

            .payment-method-info p {
                font-size: 12px;
            }
        }
    </style>

    <script>
        // Handle payment form submission
        document.getElementById('paymentForm')?.addEventListener('submit', async function(e) {
            e.preventDefault();

            const submitBtn = document.getElementById('submitPaymentBtn');
            const formData = new FormData(this);

            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Uploading...';

            try {
                const response = await fetch('upload_payment.php', {
                    method: 'POST',
                    body: formData
                });

                const result = await response.json();

                if (result.success && result.show_receipt && result.booking) {
                    showPickupReceipt(result.booking);
                } else if (result.success) {
                    alert(result.message);
                    window.location.href = 'coffee-landing.php';
                } else {
                    alert(result.message || 'Failed to submit payment. Please try again.');
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit Payment Proof';
                }
            } catch (error) {
                console.error('Error:', error);
                alert('An error occurred. Please try again.');
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit Payment Proof';
            }
        });

        // Show pickup receipt
        function showPickupReceipt(order) {
            const receiptBody = document.getElementById('receiptBody');
            const now = new Date();

            receiptBody.innerHTML = `
                <div class="receipt-section">
                    <h3>Receipt Information</h3>
                    <div class="receipt-row">
                        <span>Receipt Number:</span>
                        <strong>${order.reservation_id}</strong>
                    </div>
                    <div class="receipt-row">
                        <span>Order Type:</span>
                        <span>PICKUP</span>
                    </div>
                    <div class="receipt-row">
                        <span>Date & Time:</span>
                        <span>${now.toLocaleString('en-US', { 
                            year: 'numeric', 
                            month: 'long', 
                            day: 'numeric',
                            hour: '2-digit',
                            minute: '2-digit'
                        })}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Payment Method:</span>
                        <span>${(order.payment_method || 'gcash').toUpperCase()}</span>
                    </div>
                </div>
                
                <div class="receipt-section">
                    <h3>Order Items</h3>
                    <table class="receipt-items-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Size</th>
                                <th>Qty</th>
                                <th>Price</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${order.cart_items.map(item => `
                                <tr>
                                    <td>${item.name}</td>
                                    <td>${item.size || '-'}</td>
                                    <td>${item.quantity}</td>
                                    <td>₱${parseFloat(item.price).toFixed(2)}</td>
                                    <td>₱${(parseFloat(item.price) * parseInt(item.quantity)).toFixed(2)}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
                
                <div class="receipt-total">
                    <div class="receipt-total-row grand">
                        <span>Total Amount:</span>
                        <span>₱${parseFloat(order.total_amount).toFixed(2)}</span>
                    </div>
                </div>
            `;

            const receiptModal = document.getElementById('receiptModal');
            receiptModal.classList.add('active');
            receiptModal.style.display = 'flex';
        }

        function closeReceiptModal() {
            const receiptModal = document.getElementById('receiptModal');
            receiptModal.classList.remove('active');
            receiptModal.style.display = 'none';
            window.location.href = 'coffee-landing.php';
        }

        function printReceipt() {
            window.print();
        }

        // Open FAQ Modal
        function openFaqModal(event) {
            if (event) event.preventDefault();
            const modal = document.getElementById('faqModal');
            if (modal) {
                modal.classList.add('active');
                document.body.style.overflow = 'hidden';
            }
        }

        // Close FAQ Modal
        function closeFaqModal() {
            const modal = document.getElementById('faqModal');
            if (modal) {
                modal.classList.remove('active');
                document.body.style.overflow = 'auto';
            }
        }

        // Close FAQ modal when clicking outside (Overlay click)
        document.getElementById('faqModal')?.addEventListener('click', function(event) {
            if (event.target === this) {
                closeFaqModal();
            }
        });

        // --- Accordion Logic for FAQ Items ---
        document.addEventListener('DOMContentLoaded', function() {
            const faqQuestions = document.querySelectorAll('.faq-question');

            faqQuestions.forEach(question => {
                question.addEventListener('click', function() {
                    const item = this.parentElement;
                    const answer = this.nextElementSibling;

                    // Toggle active class on the item
                    item.classList.toggle('active');

                    // Toggle max-height for smooth slide effect
                    if (item.classList.contains('active')) {
                        answer.style.maxHeight = answer.scrollHeight + "px";
                    } else {
                        answer.style.maxHeight = null;
                    }

                    // Optional: Close other open items (Accordion style)
                    // Uncomment below if you want only one open at a time
                    /*
                    document.querySelectorAll('.faq-item').forEach(otherItem => {
                        if (otherItem !== item && otherItem.classList.contains('active')) {
                            otherItem.classList.remove('active');
                            otherItem.querySelector('.faq-answer').style.maxHeight = null;
                        }
                    });
                    */
                });
            });
        });

        // Show payment section
        function showPaymentSection() {
            const paymentSection = document.getElementById('paymentSection');
            paymentSection.classList.add('active');

            // Scroll to payment section
            paymentSection.scrollIntoView({
                behavior: 'smooth',
                block: 'start'
            });

            // Hide checkout button
            document.getElementById('proceedCheckoutBtn').style.display = 'none';
        }

        // Display selected file name
        function displayFileName() {
            const input = document.getElementById('proofOfPayment');
            const fileNameDisplay = document.getElementById('fileName');
            const submitBtn = document.getElementById('submitPaymentBtn');

            if (input.files.length > 0) {
                fileNameDisplay.textContent = input.files[0].name;
                submitBtn.disabled = false;
            } else {
                fileNameDisplay.textContent = 'No file chosen';
                submitBtn.disabled = true;
            }
        }

        function backToCart() {
            const paymentSection = document.getElementById('paymentSection');
            const proceedBtn = document.getElementById('proceedCheckoutBtn');

            if (paymentSection) {
                paymentSection.style.display = 'none';
            }

            if (proceedBtn) {
                proceedBtn.style.display = 'inline-block';
            }

            // Scroll back to cart summary
            window.scrollTo({
                top: 0,
                behavior: 'smooth'
            });
        }

        // Dark mode support
        function toggleDarkMode() {
            document.body.classList.toggle('dark-mode');
            localStorage.setItem('darkMode', document.body.classList.contains('dark-mode') ? 'enabled' : 'disabled');
            updateDarkModeIcon();
        }

        function updateDarkModeIcon() {
            const icon = document.getElementById('darkModeIcon');
            if (icon) {
                icon.className = document.body.classList.contains('dark-mode') ? 'fa-solid fa-sun fa-2xl' : 'fa-solid fa-moon fa-2xl';
            }
        }

        // Apply saved preference
        if (localStorage.getItem('darkMode') === 'enabled') {
            document.body.classList.add('dark-mode');
        }

        window.addEventListener('load', updateDarkModeIcon);

        function openAboutModal(event) {
            if (event) event.preventDefault();
            const modal = document.getElementById('aboutModal');
            if (modal) {
                modal.classList.add('active');
                document.body.style.overflow = 'hidden';
            }
        }

        function closeAboutModal() {
            const modal = document.getElementById('aboutModal');
            if (modal) {
                modal.classList.remove('active');
                document.body.style.overflow = 'auto';
            }
        }

        function openTermsModal(event) {
            if (event) event.preventDefault();
            const modal = document.getElementById('termsModal');
            if (modal) {
                modal.classList.add('active');
                document.body.style.overflow = 'hidden';
            }
        }

        function closeTermsModal() {
            const modal = document.getElementById('termsModal');
            if (modal) {
                modal.classList.remove('active');
                document.body.style.overflow = 'auto';
            }
        }

        function openPrivacyModal(event) {
            if (event) event.preventDefault();
            const modal = document.getElementById('privacyModal');
            if (modal) {
                modal.classList.add('active');
                document.body.style.overflow = 'hidden';
            }
        }

        function closePrivacyModal() {
            const modal = document.getElementById('privacyModal');
            if (modal) {
                modal.classList.remove('active');
                document.body.style.overflow = 'auto';
            }
        }

        document.getElementById('aboutModal')?.addEventListener('click', function(event) {
            if (event.target === this) {
                closeAboutModal();
            }
        });

        document.getElementById('termsModal')?.addEventListener('click', function(event) {
            if (event.target === this) {
                closeTermsModal();
            }
        });

        document.getElementById('privacyModal')?.addEventListener('click', function(event) {
            if (event.target === this) {
                closePrivacyModal();
            }
        });

        // Set today's date as default and minimum date
        document.addEventListener('DOMContentLoaded', function() {
            const today = new Date().toISOString().split('T')[0];
            const dateInput = document.getElementById('orderDate');
            if (dateInput) {
                dateInput.value = today;
                dateInput.setAttribute('min', today);
            }

            // Show default payment method image (GCash)
            updatePaymentMethodDisplay();

            // Add event listeners to payment method radio buttons
            const paymentRadios = document.querySelectorAll('input[name="paymentMethod"]');
            paymentRadios.forEach(radio => {
                radio.addEventListener('change', updatePaymentMethodDisplay);
            });
        });

        // Update payment method image display
        function updatePaymentMethodDisplay() {
            const selectedPayment = document.querySelector('input[name="paymentMethod"]:checked');
            if (selectedPayment) {
                const imageUrl = selectedPayment.getAttribute('data-image');
                const paymentName = selectedPayment.getAttribute('data-name');

                const displaySection = document.getElementById('paymentMethodDisplay');
                const imageElement = document.getElementById('selectedPaymentImage');
                const nameElement = document.getElementById('selectedPaymentName');

                if (displaySection && imageElement && nameElement) {
                    imageElement.src = imageUrl;
                    imageElement.alt = paymentName;
                    nameElement.textContent = paymentName;
                    displaySection.style.display = 'block';

                    // Smooth scroll to show the image
                    displaySection.scrollIntoView({
                        behavior: 'smooth',
                        block: 'nearest'
                    });
                }
            }
        }

        let orderData = {};

        // Handle Continue to Booking button
        function continueToBooking() {
            if (cartItems.length === 0) {
                alert('Your cart is empty. Please add items before continuing to booking.');
                return;
            }

            // Store cart data in session and redirect to booking
            const formData = new FormData();
            formData.append('continue_to_booking', '1');
            formData.append('cart_data', JSON.stringify(cartItems));

            fetch('cart.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Redirect to booking page
                        window.location.href = 'booking.php?from_cart=1';
                    } else {
                        alert('Error: ' + (data.message || 'Unable to proceed to booking'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('An error occurred. Please try again.');
                });
        }

        // Handle Place Order button
        function placeOrder(event) {
            // Prevent form submission
            if (event) {
                event.preventDefault();
            }

            console.log('Place Order clicked');

            // Validate customer information
            const customerName = document.getElementById('customerName')?.value.trim();
            const referenceNum = document.getElementById('referenceNum')?.value.trim();
            const orderDate = document.getElementById('orderDate')?.value;
            const pickupTime = document.querySelector('select[name="pickupTime"]')?.value;

            console.log('Form values:', {
                customerName,
                referenceNum,
                orderDate,
                pickupTime
            });

            if (!customerName || !referenceNum || !orderDate || !pickupTime) {
                alert('Please fill in all customer information fields');
                return;
            }

            // Validate that the selected pickup datetime is not in the past
            try {
                const pickupDateTime = new Date(orderDate + 'T' + pickupTime);
                const now = new Date();
                if (pickupDateTime.getTime() <= now.getTime()) {
                    alert('Please select a pickup date and time that is in the future.');
                    return;
                }
            } catch (e) {
                console.warn('Pickup datetime validation failed', e);
            }

            // Get selected payment method
            const paymentMethodInput = document.querySelector('input[name="paymentMethod"]:checked');
            if (!paymentMethodInput) {
                alert('Please select a payment method');
                return;
            }
            const paymentMethod = paymentMethodInput.value;
            console.log('Payment method:', paymentMethod);

            // Prepare form data
            const formData = new FormData();
            formData.append('place_order', '1');
            formData.append('customerName', customerName);
            formData.append('referenceNum', referenceNum);
            formData.append('orderDate', orderDate);
            if (pickupTime) {
                formData.append('pickupTime', pickupTime);
            }
            formData.append('paymentMethod', paymentMethod);

            // Show loading indicator
            console.log('Submitting order...');

            // Submit order to cart.php
            fetch('cart.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => {
                    console.log('Response received:', response);
                    return response.text();
                })
                .then(text => {
                    console.log('Response text:', text);
                    try {
                        const data = JSON.parse(text);
                        console.log('Parsed data:', data);

                        if (data.success) {
                            // Store order data for receipt
                            orderData = data.receipt;

                            // Show success modal
                            const successModal = document.getElementById('paymentSuccessModal');
                            successModal.classList.add('active');
                            document.body.style.overflow = 'hidden';

                            // After 2 seconds, hide success modal and show receipt
                            setTimeout(() => {
                                successModal.classList.remove('active');
                                document.body.style.overflow = 'auto';

                                // Generate and show receipt
                                generatePickupReceipt(data.receipt);
                            }, 2000);
                        } else {
                            alert('Error placing order: ' + (data.message || 'Unknown error'));
                        }
                    } catch (e) {
                        console.error('JSON parse error:', e);
                        console.error('Response was:', text);
                        alert('Error: Invalid response from server. Check console for details.');
                    }
                })
                .catch(error => {
                    console.error('Fetch error:', error);
                    alert('An error occurred while placing your order. Please try again.');
                });
        }

        // Generate pickup receipt
        function generatePickupReceipt(receipt) {
            const receiptBody = document.getElementById('receiptBody');
            const now = new Date();

            // Format pickup date
            const pickupDate = new Date(receipt.orderDate);
            const formattedDate = pickupDate.toLocaleDateString('en-US', {
                year: 'numeric',
                month: 'long',
                day: 'numeric'
            });

            // Format pickup time
            const pickupTime = receipt.pickupTime;
            const [hours, minutes] = pickupTime.split(':');
            const hour = parseInt(hours);
            const ampm = hour >= 12 ? 'PM' : 'AM';
            const displayHour = hour % 12 || 12;
            const formattedTime = `${displayHour}:${minutes} ${ampm}`;

            receiptBody.innerHTML = `
                <div class="receipt-section">
                    <h3>Order Information</h3>
                    <div class="receipt-row">
                        <span>Receipt ID:</span>
                        <strong>${receipt.receiptId}</strong>
                    </div>
                    <div class="receipt-row">
                        <span>Order Type:</span>
                        <span>PICKUP</span>
                    </div>
                    <div class="receipt-row">
                        <span>Date Issued:</span>
                        <span>${now.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' })}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Time Issued:</span>
                        <span>${now.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' })}</span>
                    </div>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Customer Information</h3>
                    <div class="receipt-row">
                        <span>Name:</span>
                        <span>${receipt.customerName}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Payment Reference:</span>
                        <span>${receipt.referenceNum}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Payment Method:</span>
                        <span>${receipt.paymentMethod}</span>
                    </div>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Pickup Details</h3>
                    <div class="receipt-row">
                        <span>Pickup Date:</span>
                        <span>${formattedDate}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Pickup Time:</span>
                        <span>${formattedTime}</span>
                    </div>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Order Items</h3>
                    <table class="receipt-items-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Qty</th>
                                <th>Price</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${receipt.cartItems.map(item => `
                                <tr>
                                    <td>${item.name}</td>
                                    <td>${item.quantity}</td>
                                    <td>₱${parseFloat(item.price).toFixed(2)}</td>
                                    <td>₱${(parseFloat(item.price) * parseInt(item.quantity)).toFixed(2)}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <div class="receipt-row" style="margin-top: 15px; padding-top: 15px; border-top: 2px solid #d4b896; font-size: 1.1rem;">
                        <span><strong>Total Amount:</strong></span>
                        <strong style="font-size: 1.3rem; color: #d4b896;">₱${parseFloat(receipt.total).toFixed(2)}</strong>
                    </div>
                </div>
            `;

            // Show the receipt modal
            const receiptModal = document.getElementById('receiptModal');
            receiptModal.classList.add('active');
            receiptModal.style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function displayOrderDetails() {
            const detailsDiv = document.getElementById('orderDetailsDisplay');
            let itemsHTML = '<div style="margin: 20px 0; text-align: left; max-height: 200px; overflow-y: auto;">';
            itemsHTML += '<strong>Order Details:</strong><br>';
            itemsHTML += `<p style="margin: 5px 0; font-size: 0.9rem;"><strong>Receipt ID: ${orderData.receiptId}</strong></p>`;
            itemsHTML += `<p style="margin: 5px 0; font-size: 0.9rem;">Name: ${orderData.customerName}</p>`;
            itemsHTML += `<p style="margin: 5px 0; font-size: 0.9rem;">Reference: ${orderData.referenceNum}</p>`;
            itemsHTML += `<p style="margin: 5px 0; font-size: 0.9rem;">Payment: ${orderData.paymentMethod}</p>`;
            itemsHTML += `<p style="margin: 5px 0; font-size: 0.9rem;">Total: ₱${orderData.total.toFixed(2)}</p>`;
            itemsHTML += '</div>';
            detailsDiv.innerHTML = itemsHTML;
        }

        function downloadReceipt() {
            // Create receipt content
            let receiptContent = '========================================\n';
            receiptContent += 'THE MALVAR BAT CAVE CAFÉ\n';
            receiptContent += 'Malvar, Batangas State University Area\n';
            receiptContent += '📞 09636996688\n';
            receiptContent += '📧 info@malvarbatcavecafe.com\n';
            receiptContent += '========================================\n\n';
            receiptContent += 'ORDER RECEIPT\n\n';
            receiptContent += `Receipt ID: ${orderData.receiptId}\n`;
            receiptContent += `Order Date: ${orderData.orderTime}\n`;
            receiptContent += `Reference #: ${orderData.referenceNum}\n`;
            receiptContent += `Customer: ${orderData.customerName}\n`;
            receiptContent += `Payment Method: ${orderData.paymentMethod}\n\n`;
            receiptContent += '----------------------------------------\n';
            receiptContent += 'ITEMS:\n';
            receiptContent += '----------------------------------------\n';

            orderData.cartItems.forEach(item => {
                receiptContent += `${item.name}\n`;
                receiptContent += `  Qty: ${item.quantity} x ₱${item.price.toFixed(2)} = ₱${(item.quantity * item.price).toFixed(2)}\n`;
                if (item.size) {
                    receiptContent += `  Size: ${item.size}\n`;
                }
                receiptContent += '\n';
            });

            receiptContent += '----------------------------------------\n';
            receiptContent += `TOTAL: ₱${orderData.total.toFixed(2)}\n`;
            receiptContent += '----------------------------------------\n\n';
            receiptContent += 'Thank you for choosing\n';
            receiptContent += 'The Malvar Bat Cave Café!\n';
            receiptContent += '========================================\n';

            // Create blob and download
            const blob = new Blob([receiptContent], {
                type: 'text/plain'
            });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `Receipt_${orderData.receiptId}_${Date.now()}.txt`;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            window.URL.revokeObjectURL(url);
        }

        // Generate pickup receipt
        function generatePickupReceipt(receipt) {
            const receiptBody = document.getElementById('receiptBody');
            const now = new Date();

            // Format pickup date
            const pickupDate = new Date(receipt.orderDate);
            const formattedDate = pickupDate.toLocaleDateString('en-US', {
                year: 'numeric',
                month: 'long',
                day: 'numeric'
            });

            // Format pickup time
            const pickupTime = receipt.pickupTime;
            const [hours, minutes] = pickupTime.split(':');
            const hour = parseInt(hours);
            const ampm = hour >= 12 ? 'PM' : 'AM';
            const displayHour = hour % 12 || 12;
            const formattedTime = `${displayHour}:${minutes} ${ampm}`;

            receiptBody.innerHTML = `
                <div class="receipt-section">
                    <h3>Order Information</h3>
                    <div class="receipt-row">
                        <span>Receipt ID:</span>
                        <strong>${receipt.receiptId}</strong>
                    </div>
                    <div class="receipt-row">
                        <span>Order Type:</span>
                        <span>PICKUP</span>
                    </div>
                    <div class="receipt-row">
                        <span>Date Issued:</span>
                        <span>${now.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' })}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Time Issued:</span>
                        <span>${now.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' })}</span>
                    </div>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Customer Information</h3>
                    <div class="receipt-row">
                        <span>Name:</span>
                        <span>${receipt.customerName}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Payment Reference:</span>
                        <span>${receipt.referenceNum}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Payment Method:</span>
                        <span>${receipt.paymentMethod}</span>
                    </div>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Pickup Details</h3>
                    <div class="receipt-row">
                        <span>Pickup Date:</span>
                        <span>${formattedDate}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Pickup Time:</span>
                        <span>${formattedTime}</span>
                    </div>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Order Items</h3>
                    <table class="receipt-items-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Qty</th>
                                <th>Price</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${receipt.cartItems.map(item => `
                                <tr>
                                    <td>${item.name}</td>
                                    <td>${item.quantity}</td>
                                    <td>₱${parseFloat(item.price).toFixed(2)}</td>
                                    <td>₱${(parseFloat(item.price) * parseInt(item.quantity)).toFixed(2)}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <div class="receipt-row" style="margin-top: 15px; padding-top: 15px; border-top: 2px solid #d4b896; font-size: 1.1rem;">
                        <span><strong>Total Amount:</strong></span>
                        <strong style="font-size: 1.3rem; color: #d4b896;">₱${parseFloat(receipt.total).toFixed(2)}</strong>
                    </div>
                </div>
            `;

            // Show the receipt modal
            const receiptModal = document.getElementById('receiptModal');
            receiptModal.classList.add('active');
            receiptModal.style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }

        function closeOrderModal() {
            document.getElementById('orderSuccessModal').classList.remove('active');
            document.body.style.overflow = 'auto';
            window.location.href = 'coffee-landing.php';
        }

        // Close payment method modal when clicking outside
        document.getElementById('paymentMethodModal')?.addEventListener('click', function(event) {
            if (event.target === this) {
                closePaymentMethodModal();
            }
        });

        const paymentForm = document.getElementById('paymentForm');
        if (paymentForm) {
            paymentForm.addEventListener('submit', async function(e) {
                e.preventDefault();

                const fileInput = document.getElementById('proofOfPayment');
                if (!fileInput.files[0]) {
                    alert('Please select a proof of payment file');
                    return;
                }

                // Show success popup
                document.getElementById('orderSuccessModal').classList.add('active');

                // Auto-close after 2 seconds and submit form
                setTimeout(() => {
                    closeOrderModal();
                    // Submit the form normally
                    const formData = new FormData(paymentForm);
                    fetch('upload_payment.php', {
                            method: 'POST',
                            body: formData
                        }).then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                alert('Payment proof submitted successfully!');
                                window.location.href = 'coffee-landing.php';
                            } else {
                                alert(data.message || 'An error occurred');
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            alert('An error occurred. Please try again.');
                        });
                }, 2000);
            });
        }
    </script>
</body>

</html>