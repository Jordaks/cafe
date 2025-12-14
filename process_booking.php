<?php
session_start();
include 'dbcavecafe .php'; // Connects to the database

// Initialize response
$response = [
    'success' => false,
    'message' => '',
    'reservation_id' => ''
];

// Check if user is logged in
// if (!isset($_SESSION['isLoggedIn']) && !isset($_SESSION['isAdmin'])) {
//     $response['message'] = 'Please log in to make a reservation.';
//     echo json_encode($response);
//     exit();
// }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validate required fields (using actual form field names)
    $required_fields = ['reservation_type', 'full_name', 'email', 'person_count', 'start_time', 'end_time', 'reservation_date'];
    foreach ($required_fields as $field) {
        if (empty($_POST[$field])) {
            $response['message'] = 'Please fill in all required fields.';
            echo json_encode($response);
            exit();
        }
    }

    // Validate number of persons
    $persons = intval($_POST['person_count']);
    if ($persons < 1 || $persons > 20) {
        $response['message'] = 'Number of persons must be between 1 and 20.';
        echo json_encode($response);
        exit();
    }

    // Calculate hours and total amount
    $startTime = $_POST['start_time'];
    $endTime = $_POST['end_time'];
    $start = intval(explode(':', $startTime)[0]);
    $end = intval(explode(':', $endTime)[0]);

    if ($end <= $start) {
        // Crossing midnight
        $hours = (24 - $start) + $end;
    } else {
        $hours = $end - $start;
    }

    if ($hours <= 0) {
        $response['message'] = 'Invalid time range. End time must be after start time.';
        echo json_encode($response);
        exit();
    }

    // Calculate rate based on reservation type and persons
    $hourly_rate = 0;
    if ($_POST['reservation_type'] === 'Studying') {
        $hourly_rate = 50; // 50 per head per hour
        $total_amount = $hours * $hourly_rate * $persons;
    } else if ($_POST['reservation_type'] === 'Event') {
        $hourly_rate = 1000; // 1000 per hour
        $total_amount = $hours * $hourly_rate;
    } else {
        $total_amount = 0;
    }

    // Determine prefix based on reservation type
    $prefix = ($_POST['reservation_type'] === 'Event') ? 'RSV-EV-' : 'RSV-ST-';

    // Get the highest number for this prefix from database
    $query = "SELECT reservation_id FROM reservations WHERE reservation_id LIKE ? ORDER BY id DESC LIMIT 1";
    $stmt = $conn->prepare($query);
    $like_prefix = $prefix . '%';
    $stmt->bind_param('s', $like_prefix);
    $stmt->execute();
    $result = $stmt->get_result();

    $max_number = 0;
    if ($row = $result->fetch_assoc()) {
        $number = intval(substr($row['reservation_id'], strlen($prefix)));
        $max_number = $number;
    }
    $stmt->close();

    $reservation_id = $prefix . str_pad($max_number + 1, 3, '0', STR_PAD_LEFT);

    // Get cart items if booking with orders
    $cart_items = [];
    $cart_total = 0;
    if (!empty($_SESSION['cart'])) {
        $cart_items = $_SESSION['cart'];
        foreach ($cart_items as $item) {
            $cart_total += $item['price'] * $item['quantity'];
        }
    }

    $grand_total = $total_amount + $cart_total;
    $cart_items_json = json_encode($cart_items);
    $special_requests = htmlspecialchars($_POST['special_request'] ?? '');
    $full_name = htmlspecialchars($_POST['full_name']);
    $email = filter_var($_POST['email'], FILTER_SANITIZE_EMAIL);
    $reservation_type = $_POST['reservation_type'] === 'Event' ? 'event' : 'study';

    // Insert into database
    $insert_query = "INSERT INTO reservations (reservation_id, reservation_type, full_name, email, num_persons, 
                     reservation_date, start_time, end_time, special_requests, total, cart_items, cart_total, grand_total) 
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $stmt = $conn->prepare($insert_query);
    $stmt->bind_param(
        'ssssisssssddd',
        $reservation_id,
        $reservation_type,
        $full_name,
        $email,
        $persons,
        $_POST['reservation_date'],
        $startTime,
        $endTime,
        $special_requests,
        $total_amount,
        $cart_items_json,
        $cart_total,
        $grand_total
    );

    if ($stmt->execute()) {
        // Store reservation ID in session for payment upload
        $_SESSION['pending_reservation'] = $reservation_id;

        // Clear cart if items were included
        if (!empty($cart_items)) {
            $_SESSION['cart'] = [];
        }

        $response['success'] = true;
        $response['reservation_id'] = $reservation_id;
        $response['message'] = 'Reservation created successfully. Please proceed with payment.';
    } else {
        $response['message'] = 'Failed to save reservation: ' . $stmt->error;
    }

    $stmt->close();
}

echo json_encode($response);
