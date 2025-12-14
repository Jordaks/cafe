<?php
session_start();
include 'dbcavecafe.php'; // Connects to the database
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Maximum capacity for Studying time slots
define('STUDYING_SLOT_CAPACITY', 20);

// API endpoint to get booked time slots for a specific date
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_booked_slots') {
    $date = $_GET['date'] ?? '';
    $type = $_GET['type'] ?? 'Studying';

    if (empty($date)) {
        echo json_encode(['success' => false, 'message' => 'Date is required']);
        exit;
    }

    // Get all reservations for this date
    $stmt = $conn->prepare("SELECT start_time, end_time, reservation_type, person_count 
                            FROM reservations 
                            WHERE reservation_date = ?");
    $stmt->bind_param('s', $date);
    $stmt->execute();
    $result = $stmt->get_result();

    $reservations = [];
    while ($row = $result->fetch_assoc()) {
        $reservations[] = $row;
    }
    $stmt->close();

    // Define all possible time slots (cafe hours: 1PM to 1AM)
    $allTimeSlots = [
        '13:00',
        '14:00',
        '15:00',
        '16:00',
        '17:00',
        '18:00',
        '19:00',
        '20:00',
        '21:00',
        '22:00',
        '23:00',
        '00:00',
        '01:00'
    ];

    $bookedSlots = [];
    $blockedStartTimes = [];  // For Event type - which start times are blocked
    $blockedEndTimes = [];    // For Event type - which end times are blocked

    if ($type === 'Event') {
        // For Event reservations: Check each time slot against ALL existing reservations
        // A time is blocked if it falls within or overlaps any existing reservation

        foreach ($allTimeSlots as $timeSlot) {
            $slotHour = intval(substr($timeSlot, 0, 2));

            // Check if this time slot overlaps with any existing reservation
            foreach ($reservations as $res) {
                $resStartHour = intval(substr($res['start_time'], 0, 2));
                $resEndHour = intval(substr($res['end_time'], 0, 2));

                // Handle midnight crossing (e.g., 23:00 to 01:00)
                // Convert to a continuous scale where hours after midnight are 24+
                $adjustedSlotHour = $slotHour;
                $adjustedResStart = $resStartHour;
                $adjustedResEnd = $resEndHour;

                // If slot hour is AM (0-1), add 24 for comparison
                if ($slotHour >= 0 && $slotHour <= 1) {
                    $adjustedSlotHour = $slotHour + 24;
                }

                // If reservation end is AM (0-1), add 24
                if ($resEndHour >= 0 && $resEndHour <= 1) {
                    $adjustedResEnd = $resEndHour + 24;
                }

                // If reservation start is AM (0-1) and we're comparing PM times
                if ($resStartHour >= 0 && $resStartHour <= 1 && $resEndHour >= 0 && $resEndHour <= 1) {
                    $adjustedResStart = $resStartHour + 24;
                }

                // Check if slot falls within the reservation time range
                // A slot is blocked if: start <= slot < end
                if ($adjustedSlotHour >= $adjustedResStart && $adjustedSlotHour < $adjustedResEnd) {
                    if (!in_array($timeSlot, $blockedStartTimes)) {
                        $blockedStartTimes[] = $timeSlot;
                    }
                }

                // For end times: block if it would overlap (slot > start AND slot <= end)
                if ($adjustedSlotHour > $adjustedResStart && $adjustedSlotHour <= $adjustedResEnd) {
                    if (!in_array($timeSlot, $blockedEndTimes)) {
                        $blockedEndTimes[] = $timeSlot;
                    }
                }
            }
        }

        // Also add the exact reservation ranges to bookedSlots for display
        foreach ($reservations as $res) {
            $bookedSlots[] = [
                'start_time' => $res['start_time'],
                'end_time' => $res['end_time'],
                'is_full' => true,
                'current_persons' => intval($res['person_count']),
                'remaining_capacity' => 0,
                'has_event' => ($res['reservation_type'] === 'Event'),
                'reservation_type' => $res['reservation_type']
            ];
        }
    } else {
        // For Studying: 
        // 1. Block any time slots that overlap with Event reservations
        // 2. Group by exact time slots and count persons for capacity

        // First, find all Event reservations and calculate blocked times
        $eventReservations = array_filter($reservations, function ($res) {
            return $res['reservation_type'] === 'Event';
        });

        // Calculate blocked time slots from Event reservations
        foreach ($allTimeSlots as $timeSlot) {
            $slotHour = intval(substr($timeSlot, 0, 2));

            foreach ($eventReservations as $event) {
                $eventStartHour = intval(substr($event['start_time'], 0, 2));
                $eventEndHour = intval(substr($event['end_time'], 0, 2));

                // Handle midnight crossing - convert to continuous scale
                $adjustedSlotHour = $slotHour;
                $adjustedEventStart = $eventStartHour;
                $adjustedEventEnd = $eventEndHour;

                // If slot hour is AM (0-1), add 24 for comparison
                if ($slotHour >= 0 && $slotHour <= 1) {
                    $adjustedSlotHour = $slotHour + 24;
                }

                // If event end is AM (0-1), add 24 (event crosses midnight)
                if ($eventEndHour >= 0 && $eventEndHour <= 1) {
                    $adjustedEventEnd = $eventEndHour + 24;
                }

                // If event start is AM (0-1) and end is also AM
                if ($eventStartHour >= 0 && $eventStartHour <= 1 && $eventEndHour >= 0 && $eventEndHour <= 1) {
                    $adjustedEventStart = $eventStartHour + 24;
                }

                // Block start times: slot falls within event range (start <= slot < end)
                if ($adjustedSlotHour >= $adjustedEventStart && $adjustedSlotHour < $adjustedEventEnd) {
                    if (!in_array($timeSlot, $blockedStartTimes)) {
                        $blockedStartTimes[] = $timeSlot;
                    }
                }

                // Block end times: would overlap with event (slot > start AND slot <= end)
                if ($adjustedSlotHour > $adjustedEventStart && $adjustedSlotHour <= $adjustedEventEnd) {
                    if (!in_array($timeSlot, $blockedEndTimes)) {
                        $blockedEndTimes[] = $timeSlot;
                    }
                }
            }
        }

        // Now process Studying slot capacity (only for non-blocked slots)
        $slotCounts = [];

        foreach ($reservations as $res) {
            $slotKey = $res['start_time'] . '-' . $res['end_time'];

            if (!isset($slotCounts[$slotKey])) {
                $slotCounts[$slotKey] = [
                    'start_time' => $res['start_time'],
                    'end_time' => $res['end_time'],
                    'total_persons' => 0,
                    'has_event' => false
                ];
            }

            if ($res['reservation_type'] === 'Studying') {
                $slotCounts[$slotKey]['total_persons'] += intval($res['person_count']);
            } else if ($res['reservation_type'] === 'Event') {
                $slotCounts[$slotKey]['has_event'] = true;
            }
        }

        // Determine which slots are full
        foreach ($slotCounts as $slotKey => $slotData) {
            $isFull = $slotData['has_event'] || $slotData['total_persons'] >= STUDYING_SLOT_CAPACITY;
            $remainingCapacity = STUDYING_SLOT_CAPACITY - $slotData['total_persons'];

            $bookedSlots[] = [
                'start_time' => $slotData['start_time'],
                'end_time' => $slotData['end_time'],
                'is_full' => $isFull,
                'current_persons' => $slotData['total_persons'],
                'remaining_capacity' => max(0, $remainingCapacity),
                'has_event' => $slotData['has_event']
            ];
        }
    }

    echo json_encode([
        'success' => true,
        'booked_slots' => $bookedSlots,
        'blocked_start_times' => $blockedStartTimes,
        'blocked_end_times' => $blockedEndTimes,
        'capacity' => STUDYING_SLOT_CAPACITY,
        'reservation_type' => $type
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Collect POST data
    $reservationType = $_POST['reservationType'] ?? '';
    $fullName = trim($_POST['fullName'] ?? '');
    $email = $_POST['email'] ?? '';

    // Validate full name - letters, spaces, dots, and hyphens only
    if (!preg_match("/^[a-zA-Z\s.'-]+$/", $fullName)) {
        echo json_encode([
            'success' => false,
            'message' => 'Full name must contain only letters, spaces, dots, and hyphens. Numbers are not allowed.'
        ]);
        exit;
    }
    $personCount = intval($_POST['persons'] ?? 0);
    $reservationDate = $_POST['reservation_date'] ?? '';
    $startTime = $_POST['startTime'] ?? '';
    $endTime = $_POST['endTime'] ?? '';
    $specialRequests = $_POST['specialRequests'] ?? '';
    $totalAmount = floatval($_POST['totalAmount'] ?? 0);

    // Check for time slot availability based on reservation type
    // For Studying: Allow up to 20 PERSONS per slot (not reservations)
    // For Event: Only 1 booking per slot (exclusive)

    if ($reservationType === 'Studying') {
        // Sum existing person_count for this exact time slot
        $countStmt = $conn->prepare("SELECT COALESCE(SUM(person_count), 0) as total_persons FROM reservations 
                                      WHERE reservation_date = ? 
                                      AND start_time = ? 
                                      AND end_time = ?");
        $countStmt->bind_param('sss', $reservationDate, $startTime, $endTime);
        $countStmt->execute();
        $countResult = $countStmt->get_result();
        $countRow = $countResult->fetch_assoc();
        $currentPersons = intval($countRow['total_persons']);
        $countStmt->close();

        // Also check if there's an Event booking for this slot (Events block all studying)
        $eventStmt = $conn->prepare("SELECT reservation_ID FROM reservations 
                                      WHERE reservation_date = ? 
                                      AND start_time = ? 
                                      AND end_time = ? 
                                      AND reservation_type = 'Event'");
        $eventStmt->bind_param('sss', $reservationDate, $startTime, $endTime);
        $eventStmt->execute();
        $eventResult = $eventStmt->get_result();
        $hasEvent = $eventResult->num_rows > 0;
        $eventStmt->close();

        if ($hasEvent) {
            echo json_encode([
                'success' => false,
                'message' => 'This time slot has an event scheduled. Please choose another available time.'
            ]);
            exit;
        }

        // Check if adding this reservation would exceed capacity
        if ($currentPersons + $personCount > STUDYING_SLOT_CAPACITY) {
            $remainingSpots = STUDYING_SLOT_CAPACITY - $currentPersons;
            if ($remainingSpots <= 0) {
                echo json_encode([
                    'success' => false,
                    'message' => 'This time slot is full. Please choose another available time.'
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => "This time slot only has $remainingSpots spot(s) remaining. Please reduce your party size or choose another time."
                ]);
            }
            exit;
        }
    } else {
        // For Event reservations: Check if ANY reservation exists for this slot
        $conflictStmt = $conn->prepare("SELECT reservation_ID FROM reservations 
                                         WHERE reservation_date = ? 
                                         AND start_time = ? 
                                         AND end_time = ?");
        $conflictStmt->bind_param('sss', $reservationDate, $startTime, $endTime);
        $conflictStmt->execute();
        $conflictResult = $conflictStmt->get_result();

        if ($conflictResult->num_rows > 0) {
            echo json_encode([
                'success' => false,
                'message' => 'This time slot is already taken. Please choose another available time.'
            ]);
            $conflictStmt->close();
            exit;
        }
        $conflictStmt->close();
    }

    // Generate custom reservation ID first based on reservation type
    $prefix = ($reservationType === 'Event') ? 'RSV-EV-' : 'RSV-ST-';

    // Get count of reservations of this type
    $countStmt = $conn->prepare("SELECT COUNT(*) as count FROM reservations WHERE reservation_type = ?");
    $countStmt->bind_param('s', $reservationType);
    $countStmt->execute();
    $result = $countStmt->get_result();
    $row = $result->fetch_assoc();
    $count = $row['count'] + 1; // Increment for the new reservation
    $countStmt->close();

    // Format the reservation ID with leading zeros
    $custom_reservation_id = $prefix . str_pad($count, 3, '0', STR_PAD_LEFT);

    // Check if this reservation came from cart (has cart items in session)
    $itemName = null;
    $itemQty = null;
    $itemPrice = null;

    if (!empty($_SESSION['cart'])) {
        // Combine all cart items into strings for storage
        $itemNames = [];
        $itemQtys = [];
        $itemPrices = [];

        foreach ($_SESSION['cart'] as $item) {
            $itemNames[] = $item['name'];
            $itemQtys[] = $item['quantity'];
            $itemPrices[] = $item['price'];
        }

        // Store as comma-separated values
        $itemName = implode(', ', $itemNames);
        $itemQty = implode(', ', $itemQtys);
        $itemPrice = implode(', ', $itemPrices);
    }

    // Check if this reservation came from cart (has order_book_id in session)
    if (isset($_SESSION['order_book_id']) && !empty($_SESSION['order_book_id'])) {
        // Update the existing order_book record with reservation details
        $orderBookId = $_SESSION['order_book_id'];

        $orderStmt = $conn->prepare("UPDATE order_book SET 
            reservation_type = ?,
            full_name = ?,
            email = ?,
            person_count = ?,
            reservation_date = ?,
            start_time = ?,
            end_time = ?,
            requests = ?
        WHERE reservation_id = ?");

        $orderStmt->bind_param(
            'ssisssssi',
            $reservationType,
            $fullName,
            $email,
            $personCount,
            $reservationDate,
            $startTime,
            $endTime,
            $specialRequests,
            $orderBookId
        );

        if ($orderStmt->execute()) {
            // Also insert into reservations table with cart items
            $stmt = $conn->prepare("INSERT INTO reservations (
                reservation_ID,
                reservation_type,
                full_name,
                email,
                person_count,
                reservation_date,
                start_time,
                end_time,
                special_request,
                item_name,
                item_qty,
                item_price,
                total_amount
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

            $stmt->bind_param(
                'ssssisssssssd',
                $custom_reservation_id,
                $reservationType,
                $fullName,
                $email,
                $personCount,
                $reservationDate,
                $startTime,
                $endTime,
                $specialRequests,
                $itemName,
                $itemQty,
                $itemPrice,
                $totalAmount
            );
            $stmt->execute();
            $stmt->close();

            $_SESSION['reservation_id'] = $custom_reservation_id;
            $_SESSION['db_reservation_id'] = $orderBookId;

            // Clear the cart data from session
            unset($_SESSION['booking_cart']);
            unset($_SESSION['order_book_id']);
            unset($_SESSION['cart']);

            echo json_encode([
                'success' => true,
                'reservation_id' => $custom_reservation_id,
                'message' => 'Reservation with order created successfully!'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Error: ' . $orderStmt->error
            ]);
        }

        $orderStmt->close();
        exit;
    }

    // Normal reservation - save to reservations table
    // Cart item details are already populated above from $_SESSION['cart']

    $stmt = $conn->prepare("INSERT INTO reservations (
                reservation_ID,
                reservation_type,
                full_name,
                email,
                person_count,
                reservation_date,
                start_time,
                end_time,
                special_request,
                item_name,
                item_qty,
                item_price,
                total_amount
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $stmt->bind_param(
        'ssssisssssssd',
        $custom_reservation_id,
        $reservationType,
        $fullName,
        $email,
        $personCount,
        $reservationDate,
        $startTime,
        $endTime,
        $specialRequests,
        $itemName,
        $itemQty,
        $itemPrice,
        $totalAmount
    );

    if ($stmt->execute()) {
        $db_id = $conn->insert_id;

        $_SESSION['reservation_id'] = $custom_reservation_id;
        $_SESSION['db_reservation_id'] = $db_id;

        echo json_encode([
            'success' => true,
            'reservation_id' => $custom_reservation_id,
            'message' => 'Reservation created successfully!'
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Error: ' . $stmt->error
        ]);
    }
    $stmt->close();
    exit;
}

// Initialize cart
if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0, user-scalable=yes">
    <title>Booking - The Malvar Bat Cave Cafe</title>
    <link rel="icon" type="image/png" href="./images/icon.png">
    <link rel="stylesheet" href="responsive-utilities.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="coffee-landing.css?v=<?php echo time(); ?>">
    <script src="https://kit.fontawesome.com/8196c78746.js" crossorigin="anonymous"></script>
    <script src="common.js" defer></script>
    <style>
        /* ===================================================
           BOOKING PAGE STYLES - Mobile-First Responsive
           ===================================================*/

        /* Global overflow prevention */
        html,
        body {
            overflow-x: hidden;
            max-width: 100vw;
        }

        /* Booking Page Styles */
        .booking-page {
            min-height: 100vh;
            background: linear-gradient(180deg, rgba(10, 8, 6, 0.6) 0%, rgba(15, 12, 9, 0.6) 50%, rgba(12, 9, 7, 0.6) 100%), url('images/bgbooking1.png');
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
            background-attachment: fixed;
            padding: 100px 20px 0;
            overflow-x: hidden;
        }

        .booking-container {
            max-width: 1600px;
            margin: 0 auto;
        }

        .booking-content-wrapper {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
            align-items: start;
        }

        .booking-content-wrapper.with-cart {
            grid-template-columns: 400px 1fr 1fr;
        }

        .booking-header {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 20px;
            margin-bottom: 50px;
            max-width: 1200px;
            margin-left: auto;
            margin-right: auto;
            position: relative;
        }

        .booking-coffee-img {
            width: 300px;
            height: auto;
            flex-shrink: 0;
            animation: zoomInOut 4s ease-in-out infinite;
            filter: drop-shadow(0 5px 15px rgba(0, 0, 0, 0.3));
            transition: transform 0.3s ease;
        }

        .booking-coffee-img:hover {
            animation-play-state: paused;
            transform: scale(1.05);
            filter: drop-shadow(0 8px 20px rgba(0, 0, 0, 0.4));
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

        @keyframes wiggle {

            0%,
            100% {
                transform: rotate(0deg) translateY(0px);
            }

            25% {
                transform: rotate(-3deg) translateY(-5px);
            }

            50% {
                transform: rotate(0deg) translateY(0px);
            }

            75% {
                transform: rotate(3deg) translateY(-5px);
            }
        }

        .booking-text-box {
            background: #e8d4a8;
            border: 5px solid #1a1a1a;
            border-radius: 60px;
            padding: 30px 70px;
            box-shadow: 8px 8px 0px #1a1a1a;
            flex: 1;
            max-width: 900px;
        }

        .booking-header h1 {
            font-family: 'Donau', 'Arial Black', sans-serif;
            font-size: 36px;
            text-align: center;
            position: relative;
            z-index: 1;
            margin: 0;
            font-weight: 700;
            color: #1a1a1a;
            text-transform: uppercase;
            letter-spacing: 0px;
            line-height: 1.3;
        }

        .booking-header p {
            text-align: center;
            margin: 10px 0 0 0;
            color: #2c1810;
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

        .coffee-beans-top .bean:nth-child(1) {
            animation-delay: 0s;
        }

        .coffee-beans-top .bean:nth-child(2) {
            animation-delay: 0.5s;
        }

        .coffee-beans-top .bean:nth-child(3) {
            animation-delay: 1s;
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

        /* Form Container */
        .booking-form-wrapper {
            background: #e8d4a8;
            border-radius: 20px;
            padding: 40px;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.5);
            margin-bottom: 30px;
        }

        .booking-form-wrapper h2 {
            color: #2c1810;
            margin-bottom: 30px;
            font-size: 1.8rem;
            border-bottom: 3px solid #d4b896;
            padding-bottom: 15px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 20px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group.full-width {
            grid-column: 1 / -1;
        }

        .form-group label {
            color: #2c1810;
            font-weight: 600;
            margin-bottom: 8px;
            font-size: 0.95rem;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            padding: 12px 15px;
            border: 2px solid #e5e7eb;
            border-radius: 10px;
            font-size: 1rem;
            transition: all 0.3s ease;
            font-family: 'Segoe UI', Arial, sans-serif;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #d4b896;
            box-shadow: 0 0 0 3px rgba(212, 184, 150, 0.1);
        }

        .form-group textarea {
            resize: vertical;
            min-height: 100px;
        }

        /* Booked Time Slot Styling */
        .form-group select option.booked-slot {
            color: #dc2626;
            background-color: #fee2e2;
        }

        .form-group select option:disabled {
            color: #9ca3af;
            background-color: #f3f4f6;
        }

        .form-group select option.booked-slot:disabled {
            color: #dc2626;
            background-color: #fee2e2;
        }

        /* Partial (partially booked) slot styling */
        .form-group select option.partial-slot {
            color: #d97706;
            background-color: #fef3c7;
        }

        /* Time Slot Error Message */
        .time-slot-error {
            background: #fee2e2;
            color: #dc2626;
            padding: 12px 15px;
            border-radius: 8px;
            margin: 10px 0;
            font-size: 14px;
            border-left: 4px solid #dc2626;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        /* Legend for time slots */
        .time-slot-legend {
            display: flex;
            gap: 15px;
            margin-top: 8px;
            font-size: 12px;
            color: #6b7280;
        }

        .time-slot-legend span {
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .legend-available {
            width: 12px;
            height: 12px;
            background: #d1fae5;
            border: 1px solid #10b981;
            border-radius: 3px;
        }

        .legend-partial {
            width: 12px;
            height: 12px;
            background: #fef3c7;
            border: 1px solid #d97706;
            border-radius: 3px;
        }

        .legend-booked {
            width: 12px;
            height: 12px;
            background: #fee2e2;
            border: 1px solid #dc2626;
            border-radius: 3px;
        }

        /* Booked Slots Info */
        .booked-slots-info {
            font-size: 12px;
            color: #6b7280;
            margin-top: 8px;
            padding: 8px 12px;
            background: #f3f4f6;
            border-radius: 6px;
            display: none;
        }

        .booked-slots-info i {
            color: #3b82f6;
            margin-right: 5px;
        }

        /* Price Display */
        .price-display {
            background: rgba(255, 224, 185, 0.9);
            padding: 20px;
            border-radius: 10px;
            margin: 20px 0;
            border-left: 4px solid #d4b896;
        }

        .price-display p {
            margin: 5px 0;
            color: #2c1810;
        }

        .price-display .total-price {
            font-size: 1.5rem;
            font-weight: 700;
            color: #d4b896;
            margin-top: 10px;
        }

        /* Payment Section - Under Map */
        .payment-section {
            display: none;
            width: 100%;
            margin-top: 30px;
            animation: slideDown 0.3s ease;
        }

        .payment-section.active {
            display: block;
        }

        .payment-modal-content {
            background: #fff;
            border-radius: 20px;
            width: 100%;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.1);
            position: relative;
        }

        .payment-modal-header {
            background: linear-gradient(135deg, #8B4513 0%, #654321 100%);
            color: white;
            padding: 25px 30px;
            border-radius: 20px 20px 0 0;
            position: relative;
        }

        .payment-modal-header h3 {
            margin: 0;
            font-size: 1.8rem;
            font-weight: 700;
        }

        .payment-modal-header p {
            margin: 8px 0 0 0;
            opacity: 0.9;
            font-size: 0.95rem;
        }

        .payment-modal-close {
            position: absolute;
            top: 20px;
            right: 25px;
            background: rgba(255, 255, 255, 0.2);
            border: none;
            color: white;
            font-size: 28px;
            width: 40px;
            height: 40px;
            border-radius: 50%;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.3s ease;
            line-height: 1;
        }

        .payment-modal-close:hover {
            background: rgba(255, 255, 255, 0.3);
            transform: rotate(90deg);
        }

        .payment-modal-body {
            padding: 30px;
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

        .qr-payment-container {
            display: flex;
            flex-direction: column;
            gap: 25px;
            max-width: 500px;
            margin: 0 auto;
        }

        .payment-step {
            background: #faf3e0;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.1);
            border: 2px solid #e5d4b5;
        }

        .payment-step h4 {
            margin: 0 0 15px 0;
            color: #2c1810;
            font-size: 1.2rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .step-number {
            background: #d4b896;
            color: white;
            width: 30px;
            height: 30px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.9rem;
            font-weight: 700;
        }

        .qr-code-box {
            text-align: center;
            padding: 20px 0;
        }

        .qr-code-box img {
            max-width: 250px;
            width: 100%;
            height: auto;
            border: 3px solid #d4b896;
            border-radius: 10px;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.1);
            margin: 10px 0;
        }

        .select-payment-btn {
            width: 100%;
            padding: 15px;
            background: #d4b896;
            color: white;
            border: none;
            border-radius: 10px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }

        .select-payment-btn:hover {
            background: #c9964c;
            transform: translateY(-2px);
        }

        .reference-input-wrapper {
            margin-bottom: 20px;
        }

        .reference-input-wrapper input:focus {
            outline: none;
            border-color: #d4b896;
            box-shadow: 0 0 0 3px rgba(212, 184, 150, 0.1);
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
            padding: 15px 20px;
            background: #d4b896;
            color: white;
            text-align: center;
            border-radius: 10px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-weight: 600;
        }

        .file-upload-label:hover {
            background: #c9964c;
            transform: translateY(-2px);
        }

        .file-name-display {
            margin-top: 10px;
            color: #2c1810;
            font-size: 0.9rem;
        }

        /* Buttons */
        .btn-primary {
            background: linear-gradient(135deg, #8B4513 0%, #654321 100%);
            color: white;
            padding: 15px 40px;
            border: none;
            border-radius: 10px;
            font-size: 1.1rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.3s ease;
            width: 100%;
            margin-top: 20px;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(212, 184, 150, 0.3);
        }

        .btn-primary:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }

        /* Map Section */
        .map-section {
            background: #e8d4a8;
            border-radius: 20px;
            padding: 30px;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.5);
            height: fit-content;
        }

        .map-section h3 {
            color: #2c1810;
            margin-bottom: 20px;
            font-size: 1.5rem;
        }

        .map-section iframe {
            width: 100%;
            height: 500px;
            border: none;
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.3);
            transform: perspective(1000px) rotateY(5deg);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }

        .map-section iframe:hover {
            transform: perspective(1000px) rotateY(0deg);
            box-shadow: 0 15px 40px rgba(0, 0, 0, 0.4);
        }

        /* Cart Items Column in Booking */
        .booking-cart-section {
            background: #e8d4a8;
            border-radius: 20px;
            padding: 30px;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.5);
            display: none;
        }

        .booking-cart-section.show {
            display: block;
        }

        .booking-cart-section h3 {
            color: #2c1810;
            margin-bottom: 20px;
            font-size: 1.5rem;
            border-bottom: 3px solid #d4b896;
            padding-bottom: 15px;
        }

        .booking-cart-item {
            display: flex;
            gap: 15px;
            padding: 15px;
            background: #f5ecd7;
            border-radius: 15px;
            margin-bottom: 15px;
            align-items: center;
        }

        .booking-cart-item img {
            width: 60px;
            height: 60px;
            border-radius: 10px;
            object-fit: cover;
        }

        .booking-cart-item-details {
            flex: 1;
        }

        .booking-cart-item-name {
            font-weight: 600;
            color: #2c1810;
            font-size: 14px;
            margin-bottom: 5px;
        }

        .booking-cart-item-price {
            color: #d4b896;
            font-weight: 600;
            font-size: 13px;
        }

        .booking-cart-item-qty {
            color: #6b7280;
            font-size: 12px;
        }

        .booking-cart-total {
            margin-top: 20px;
            padding-top: 20px;
            border-top: 2px solid #d4b896;
            display: flex;
            justify-content: space-between;
            font-size: 18px;
            font-weight: 700;
            color: #2c1810;
        }

        /* Success Modal */
        .success-modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.8);
            z-index: 10000;
            justify-content: center;
            align-items: center;
        }

        .success-modal.active {
            display: flex;
        }

        .modal-content {
            background: white;
            padding: 40px;
            border-radius: 20px;
            max-width: 500px;
            text-align: center;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.5);
        }

        .modal-content .success-icon {
            font-size: 4rem;
            color: #4caf50;
            margin-bottom: 20px;
        }

        .modal-content h2 {
            color: #2c1810;
            margin-bottom: 15px;
        }

        .modal-content p {
            color: #666;
            margin-bottom: 10px;
            line-height: 1.6;
        }

        .modal-content .reservation-id {
            background: #f9fafb;
            padding: 15px;
            border-radius: 10px;
            margin: 20px 0;
            font-size: 1.2rem;
            font-weight: 700;
            color: #d4b896;
        }

        .modal-content .btn-close {
            background: #d4b896;
            color: white;
            padding: 12px 30px;
            border: none;
            border-radius: 10px;
            cursor: pointer;
            font-size: 1rem;
            font-weight: 600;
            margin-top: 20px;
        }

        /* Design Under Image */
        .design-under-wrapper {
            margin: 30px 0 0 0;
            padding: 0;
            position: relative;
            left: 50%;
            right: 50%;
            margin-left: -50vw;
            margin-right: -50vw;
            width: 100vw;
            max-width: 100vw;
            height: 150px;
            background-image: url('images/design under.png');
            background-repeat: repeat-x;
            background-size: auto 100%;
            background-position: center;
            opacity: 0.9;
            filter: drop-shadow(0 5px 15px rgba(0, 0, 0, 0.3));
            display: block;
            overflow: hidden;
        }

        .design-under-wrapper img {
            display: none;
        }

        /* Dark Mode Styles for Booking Header */
        body.dark-mode .booking-text-box {
            background: #2d2d2d;
            border-color: #404040;
            box-shadow: 8px 8px 0px #404040;
        }

        body.dark-mode .booking-header h1 {
            color: #f4dcc4;
        }

        body.dark-mode .booking-header p {
            color: #e5e5e5;
        }

        body.dark-mode .booking-coffee-img {
            filter: drop-shadow(0 5px 15px rgba(255, 255, 255, 0.1));
        }

        body.dark-mode .booking-coffee-img:hover {
            filter: drop-shadow(0 8px 20px rgba(255, 255, 255, 0.15));
        }

        /* Dark Mode - Booking Form */
        body.dark-mode .booking-form-wrapper {
            background: #2d2d2d;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.8);
        }

        body.dark-mode .booking-form-wrapper h2 {
            color: #f4dcc4;
            border-bottom-color: #d4b896;
        }

        body.dark-mode .form-group label {
            color: #e5e5e5;
            font-weight: 600;
        }

        body.dark-mode .form-group input,
        body.dark-mode .form-group select,
        body.dark-mode .form-group textarea {
            background: #1a1a1a;
            border-color: #404040;
            color: #e5e5e5;
        }

        body.dark-mode .form-group input::placeholder,
        body.dark-mode .form-group textarea::placeholder {
            color: #888;
        }

        body.dark-mode .form-group input:focus,
        body.dark-mode .form-group select:focus,
        body.dark-mode .form-group textarea:focus {
            border-color: #d4b896;
            background: #252525;
        }

        body.dark-mode .price-display {
            background: #1a1a1a;
            border-left-color: #d4b896;
        }

        body.dark-mode .price-display p {
            color: #e5e5e5;
        }

        body.dark-mode .price-display .total-price {
            color: #d4b896;
        }

        /* Dark Mode - Payment Section */
        body.dark-mode .payment-modal-content {
            background: #2b1a12;
        }

        body.dark-mode .payment-modal-header {
            background: linear-gradient(135deg, #d4b896 0%, #c9964c 100%);
            color: #1a1a1a;
        }

        body.dark-mode .payment-modal-close {
            background: rgba(0, 0, 0, 0.1);
            color: #1a1a1a;
        }

        body.dark-mode .payment-modal-close:hover {
            background: rgba(0, 0, 0, 0.2);
        }

        body.dark-mode .payment-step {
            background: #2f2015;
            border-color: #5a3e24;
        }

        body.dark-mode .payment-step h4 {
            color: #f4dcc4;
        }

        body.dark-mode .payment-step p {
            color: #d4b896;
        }

        body.dark-mode .step-number {
            background: #c9964c;
        }

        body.dark-mode .file-name-display {
            color: #e5e5e5;
        }

        body.dark-mode #reservationIdDisplay {
            background: #1a1a1a !important;
        }

        body.dark-mode #reservationIdDisplay p {
            color: #e5e5e5 !important;
        }

        body.dark-mode #resId {
            color: #d4b896 !important;
        }

        /* Dark Mode - Map Section */
        body.dark-mode .map-section {
            background: #2d2d2d;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.8);
        }

        body.dark-mode .map-section h3 {
            color: #f4dcc4;
        }

        /* Dark Mode - Buttons */
        body.dark-mode .btn-primary {
            background: linear-gradient(135deg, #d4b896 0%, #c9964c 100%);
            color: #1a1a1a;
        }

        body.dark-mode .btn-primary:hover {
            color: #f4dcc4;
        }

        body.dark-mode .reference-input-wrapper input {
            background: #2f2015;
            border-color: #5a3e24;
            color: #f4dcc4;
        }

        body.dark-mode .reference-input-wrapper input:focus {
            border-color: #d4b896;
        }

        body.dark-mode .reference-input-wrapper label {
            color: #f4dcc4;
        }

        body.dark-mode .file-upload-label {
            background: #d4b896;
            color: #1a1a1a;
        }

        body.dark-mode .file-upload-label:hover {
            background: #c9964c;
        }

        /* Dark Mode - Cart Section */
        body.dark-mode .booking-cart-section {
            background: #2d2d2d;
        }

        body.dark-mode .booking-cart-section h3 {
            color: #f4dcc4;
            border-bottom-color: #d4b896;
        }

        body.dark-mode .booking-cart-item {
            background: #1a1a1a;
        }

        body.dark-mode .booking-cart-item-name {
            color: #e5e5e5;
        }

        body.dark-mode .booking-cart-item-price,
        body.dark-mode .booking-cart-item-qty {
            color: #d4b896;
        }

        body.dark-mode .booking-cart-total {
            color: #f4dcc4;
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

        /* ===================================================
           ENHANCED RESPONSIVE DESIGN - Mobile First Approach
           ===================================================*/

        /* Global responsive text handling */
        .booking-page,
        .booking-page * {
            word-wrap: break-word;
            overflow-wrap: break-word;
        }

        /* Prevent horizontal scroll */
        .booking-page {
            overflow-x: hidden;
        }

        /* Responsive Design - Tablet (max-width: 1024px) */
        @media (max-width: 1024px) {
            .booking-content-wrapper {
                grid-template-columns: 1fr;
                gap: 25px;
            }

            .booking-content-wrapper.with-cart {
                grid-template-columns: 1fr;
                gap: 25px;
            }

            .booking-container {
                max-width: 100%;
                padding: 0 20px;
            }

            .booking-header {
                margin-bottom: 40px;
                gap: 15px;
            }

            .booking-coffee-img {
                width: 220px;
            }

            .booking-text-box {
                padding: 25px 50px;
                border-radius: 40px;
            }

            .form-grid {
                grid-template-columns: 1fr 1fr;
                gap: 15px;
            }

            .map-section iframe {
                transform: none;
                height: 450px;
            }

            .map-section iframe:hover {
                transform: none;
            }

            /* Cart section responsive */
            .booking-cart-section {
                order: -1;
            }
        }

        /* Responsive Design - Large Mobile / Small Tablet (max-width: 768px) */
        @media (max-width: 768px) {
            .booking-page {
                padding: 90px 15px 30px;
                background-size: cover;
            }

            .booking-container {
                padding: 0 10px;
            }

            .booking-header {
                flex-direction: column;
                gap: 20px;
                margin-bottom: 30px;
                padding: 0 10px;
            }

            .booking-coffee-img {
                width: 160px;
                max-width: 50%;
            }

            .booking-text-box {
                padding: 20px 25px;
                max-width: 100%;
                border-radius: 30px;
                border-width: 4px;
                box-shadow: 6px 6px 0px #1a1a1a;
            }

            .booking-header h1 {
                font-size: 22px;
                line-height: 1.3;
                word-break: break-word;
            }

            .booking-header p {
                font-size: 14px;
                line-height: 1.5;
            }

            .booking-form-wrapper {
                padding: 25px 18px;
                border-radius: 16px;
            }

            .booking-form-wrapper h2 {
                font-size: 1.4rem;
                margin-bottom: 25px;
                padding-bottom: 12px;
            }

            .form-grid {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .form-group.full-width {
                grid-column: 1;
            }

            .form-group label {
                font-size: 14px;
                margin-bottom: 6px;
            }

            /* Prevent iOS zoom on input focus */
            .form-group input,
            .form-group select,
            .form-group textarea {
                font-size: 16px;
                padding: 14px 12px;
                border-radius: 8px;
            }

            .form-group textarea {
                min-height: 90px;
            }

            .price-display {
                padding: 18px 15px;
                margin: 18px 0;
                border-radius: 8px;
            }

            .price-display p {
                font-size: 14px;
                margin: 6px 0;
            }

            .price-display .total-price {
                font-size: 1.35rem;
                margin-top: 12px;
            }

            .btn-primary {
                padding: 14px 25px;
                font-size: 1rem;
                border-radius: 8px;
            }

            /* Map section mobile */
            .map-section {
                padding: 20px 15px;
                border-radius: 16px;
            }

            .map-section h3 {
                font-size: 1.3rem;
                margin-bottom: 15px;
            }

            .map-section iframe {
                height: 320px;
                border-radius: 12px;
            }

            /* Cart section mobile */
            .booking-cart-section {
                padding: 20px 15px;
                border-radius: 16px;
            }

            .booking-cart-section h3 {
                font-size: 1.3rem;
                margin-bottom: 15px;
                padding-bottom: 12px;
            }

            .booking-cart-item {
                padding: 12px;
                border-radius: 12px;
                gap: 12px;
            }

            .booking-cart-item img {
                width: 55px;
                height: 55px;
                border-radius: 8px;
                flex-shrink: 0;
            }

            .booking-cart-item-name {
                font-size: 13px;
            }

            .booking-cart-item-price {
                font-size: 12px;
            }

            .booking-cart-total {
                font-size: 16px;
                margin-top: 15px;
                padding-top: 15px;
            }

            /* Payment section mobile */
            .payment-section {
                margin-top: 25px;
            }

            .payment-modal-content {
                border-radius: 16px;
            }

            .payment-modal-header {
                padding: 20px 18px;
                border-radius: 16px 16px 0 0;
            }

            .payment-modal-header h3 {
                font-size: 1.4rem;
                padding-right: 35px;
            }

            .payment-modal-header p {
                font-size: 0.9rem;
            }

            .payment-modal-close {
                top: 15px;
                right: 15px;
                width: 35px;
                height: 35px;
                font-size: 24px;
            }

            .payment-modal-body {
                padding: 20px 15px;
            }

            .qr-payment-container {
                gap: 20px;
                max-width: 100%;
            }

            .payment-step {
                padding: 18px 15px;
                border-radius: 12px;
            }

            .payment-step h4 {
                font-size: 1.1rem;
                gap: 8px;
                flex-wrap: wrap;
            }

            .step-number {
                width: 26px;
                height: 26px;
                font-size: 0.85rem;
                flex-shrink: 0;
            }

            .qr-code-box img {
                max-width: 200px;
            }

            .select-payment-btn {
                padding: 14px 12px;
                font-size: 0.95rem;
            }

            .file-upload-label {
                padding: 14px 15px;
                font-size: 0.95rem;
            }

            /* Design under wrapper mobile */
            .design-under-wrapper {
                height: 100px;
                margin-top: 25px;
            }

            /* Coffee beans decoration */
            .coffee-beans-top {
                gap: 15px;
                top: -25px;
            }

            .coffee-beans-top .bean {
                font-size: 22px;
            }

            /* Modal content mobile */
            .modal-content {
                padding: 30px 20px;
                margin: 15px;
                max-width: calc(100% - 30px);
                border-radius: 16px;
            }

            .modal-content .success-icon {
                font-size: 3rem;
            }

            .modal-content h2 {
                font-size: 1.4rem;
            }

            .modal-content p {
                font-size: 0.95rem;
            }

            .modal-content .reservation-id {
                font-size: 1.1rem;
                padding: 12px;
            }
        }

        /* Responsive Design - Mobile (max-width: 480px) */
        @media (max-width: 480px) {
            .booking-page {
                padding: 80px 12px 20px;
            }

            .booking-container {
                padding: 0 5px;
            }

            .booking-header {
                gap: 15px;
                margin-bottom: 25px;
                padding: 0 5px;
            }

            .booking-coffee-img {
                width: 130px;
            }

            .booking-text-box {
                padding: 18px 20px;
                border-radius: 25px;
                border-width: 3px;
                box-shadow: 5px 5px 0px #1a1a1a;
            }

            .booking-header h1 {
                font-size: 18px;
                letter-spacing: -0.5px;
            }

            .booking-header p {
                font-size: 13px;
            }

            .booking-form-wrapper {
                padding: 20px 14px;
                border-radius: 14px;
            }

            .booking-form-wrapper h2 {
                font-size: 1.25rem;
                margin-bottom: 20px;
            }

            .form-group {
                margin-bottom: 12px;
            }

            .form-group label {
                font-size: 13px;
                margin-bottom: 5px;
            }

            .form-group input,
            .form-group select,
            .form-group textarea {
                font-size: 16px;
                padding: 12px 10px;
            }

            .form-group small {
                font-size: 0.8rem;
            }

            .price-display {
                padding: 15px 12px;
            }

            .price-display p {
                font-size: 13px;
            }

            .price-display .total-price {
                font-size: 1.2rem;
            }

            .btn-primary {
                padding: 13px 20px;
                font-size: 0.95rem;
            }

            /* Map section small mobile */
            .map-section {
                padding: 15px 12px;
            }

            .map-section h3 {
                font-size: 1.2rem;
            }

            .map-section iframe {
                height: 280px;
                border-radius: 10px;
            }

            /* Cart section small mobile */
            .booking-cart-section {
                padding: 15px 12px;
            }

            .booking-cart-section h3 {
                font-size: 1.2rem;
            }

            .booking-cart-item {
                padding: 10px;
                gap: 10px;
            }

            .booking-cart-item img {
                width: 50px;
                height: 50px;
            }

            .booking-cart-item-name {
                font-size: 12px;
            }

            .booking-cart-total {
                font-size: 15px;
            }

            /* Payment section small mobile */
            .payment-modal-header {
                padding: 18px 15px;
            }

            .payment-modal-header h3 {
                font-size: 1.25rem;
            }

            .payment-modal-body {
                padding: 18px 12px;
            }

            .payment-step {
                padding: 15px 12px;
            }

            .payment-step h4 {
                font-size: 1rem;
            }

            .qr-code-box img {
                max-width: 180px;
            }

            /* Design under */
            .design-under-wrapper {
                height: 80px;
                margin-top: 20px;
            }

            .coffee-beans-top {
                gap: 10px;
                top: -20px;
            }

            .coffee-beans-top .bean {
                font-size: 18px;
            }

            /* Modal small mobile */
            .modal-content {
                padding: 25px 15px;
                margin: 10px;
                max-width: calc(100% - 20px);
            }

            .modal-content .success-icon {
                font-size: 2.5rem;
                margin-bottom: 15px;
            }

            .modal-content h2 {
                font-size: 1.25rem;
                margin-bottom: 12px;
            }

            .modal-content .reservation-id {
                font-size: 1rem;
                padding: 10px;
                margin: 15px 0;
            }

            .modal-content .btn-close {
                padding: 10px 25px;
                font-size: 0.95rem;
            }
        }

        /* Responsive Design - Extra Small Mobile (max-width: 375px) */
        @media (max-width: 375px) {
            .booking-page {
                padding: 75px 10px 15px;
            }

            .booking-header {
                gap: 12px;
            }

            .booking-coffee-img {
                width: 110px;
            }

            .booking-text-box {
                padding: 15px 18px;
                border-radius: 20px;
            }

            .booking-header h1 {
                font-size: 16px;
            }

            .booking-header p {
                font-size: 12px;
            }

            .booking-form-wrapper {
                padding: 18px 12px;
                border-radius: 12px;
            }

            .booking-form-wrapper h2 {
                font-size: 1.15rem;
            }

            .form-group input,
            .form-group select,
            .form-group textarea {
                padding: 11px 10px;
            }

            .price-display {
                padding: 12px 10px;
            }

            .price-display .total-price {
                font-size: 1.1rem;
            }

            .map-section {
                padding: 12px 10px;
            }

            .map-section iframe {
                height: 250px;
            }

            .booking-cart-section {
                padding: 12px 10px;
            }

            .design-under-wrapper {
                height: 60px;
            }
        }

        /* Responsive Design - Very Small Screens (max-width: 320px) */
        @media (max-width: 320px) {
            .booking-page {
                padding: 70px 8px 10px;
            }

            .booking-coffee-img {
                width: 90px;
            }

            .booking-text-box {
                padding: 12px 15px;
                border-radius: 15px;
            }

            .booking-header h1 {
                font-size: 14px;
            }

            .booking-header p {
                font-size: 11px;
            }

            .booking-form-wrapper {
                padding: 15px 10px;
            }

            .booking-form-wrapper h2 {
                font-size: 1.1rem;
            }

            .form-group label {
                font-size: 12px;
            }

            .form-group input,
            .form-group select,
            .form-group textarea {
                font-size: 14px;
                padding: 10px 8px;
            }

            .btn-primary {
                padding: 12px 15px;
                font-size: 0.9rem;
            }

            .map-section iframe {
                height: 220px;
            }

            .payment-modal-header h3 {
                font-size: 1.1rem;
            }

            .design-under-wrapper {
                height: 50px;
            }
        }

        /* Landscape mode adjustments for mobile */
        @media (max-width: 768px) and (orientation: landscape) {
            .booking-page {
                padding-top: 70px;
            }

            .booking-header {
                flex-direction: row;
                gap: 15px;
            }

            .booking-coffee-img {
                width: 120px;
            }

            .booking-text-box {
                flex: 1;
            }

            .map-section iframe {
                height: 250px;
            }
        }

        /* Ensure no horizontal overflow on any element */
        @media (max-width: 768px) {

            .booking-page img,
            .booking-page iframe,
            .booking-page video,
            .booking-page table {
                max-width: 100%;
            }

            /* Ensure text doesn't cause overflow */
            .booking-page h1,
            .booking-page h2,
            .booking-page h3,
            .booking-page h4,
            .booking-page p,
            .booking-page span,
            .booking-page label {
                max-width: 100%;
                word-wrap: break-word;
                overflow-wrap: break-word;
                hyphens: auto;
            }
        }
    </style>
</head>

<body>
    <!-- Header (copy from existing page) -->
    <header>
        <nav class="navbar">
            <div class="logo">
                <img src="images/icon.png" alt="The Malvar Bat Cave Cafe Logo">
                <span>The Malvar Bat <span class="tique">Cave Cafe</span></span>
            </div>
            <ul class="nav-links">
                <li><a href="coffee-landing.php">Home</a></li>
                <li><a href="special-menu.php">Menu</a></li>
                <li><a href="booking.php" class="active">Booking</a></li>
            </ul>
            <div class="nav-actions">
                <!-- Dark Mode Toggle -->
                <button type="button" class="dark-mode-btn" id="darkModeBtn" onclick="toggleDarkMode(); return false;" title="Switch to Dark Mode">
                    <i id="darkModeIcon" class="fa-solid fa-moon fa-2xl"></i>
                </button>
            </div>
        </nav>
    </header>

    <!-- Booking Page Content -->
    <div class="booking-page">
        <div class="booking-container">
            <div class="booking-header">
                <img src="images/reserve.png" alt="Reserve" class="booking-coffee-img">
                <div class="booking-text-box">
                    <h1>Reserve Your Spot</h1>
                    <p>Book your table and enjoy the perfect study or event space</p>
                </div>
            </div>
            <div class="coffee-beans-top">
                <span class="bean">☕</span>
                <span class="bean">☕</span>
                <span class="bean">☕</span>
            </div>

            <div class="booking-content-wrapper<?php echo (!empty($_SESSION['cart']) && isset($_GET['from_cart'])) ? ' with-cart' : ''; ?>">
                <!-- Cart Items Column (only show if from cart) -->
                <?php if (!empty($_SESSION['cart']) && isset($_GET['from_cart'])): ?>
                    <div class="booking-cart-section show">
                        <h3>Your Order</h3>
                        <?php
                        $total = 0;
                        foreach ($_SESSION['cart'] as $item):
                            $subtotal = $item['price'] * $item['quantity'];
                            $total += $subtotal;
                        ?>
                            <div class="booking-cart-item">
                                <img src="<?php echo htmlspecialchars($item['image']); ?>" alt="<?php echo htmlspecialchars($item['name']); ?>">
                                <div class="booking-cart-item-details">
                                    <div class="booking-cart-item-name"><?php echo htmlspecialchars($item['name']); ?></div>
                                    <div class="booking-cart-item-price">₱<?php echo number_format($item['price'], 0); ?></div>
                                    <div class="booking-cart-item-qty">Qty: <?php echo $item['quantity']; ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <div class="booking-cart-total">
                            <span>Total:</span>
                            <span>₱<?php echo number_format($total, 0); ?></span>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Left Column: Booking Form -->
                <div class="booking-form-wrapper">
                    <h2>Reservation Details</h2>
                    <form id="bookingForm" method="POST">
                        <div class="form-grid">
                            <div class="form-group full-width">
                                <label for="reservationType">Select Reservation Type *</label>
                                <select id="reservationType" name="reservationType" required>
                                    <option value="">Choose type...</option>
                                    <option value="Studying">Studying</option>
                                    <option value="Event">Event</option>
                                </select>
                            </div>

                            <div class="form-group">
                                <label for="fullName">Full Name *</label>
                                <input type="text" id="fullName" name="fullName" required placeholder="Juan Dela Cruz" pattern="[a-zA-Z\s.'-]+" title="Full name must contain only letters, spaces, dots, apostrophes, and hyphens. Numbers are not allowed.">
                                <small style="color: #666; font-size: 0.85rem; display: block; margin-top: 5px;">Letters only, no numbers allowed</small>
                            </div>

                            <div class="form-group">
                                <label for="email">Email Address *</label>
                                <input type="email" id="email" name="email" required placeholder="juan@example.com">
                            </div>

                            <div class="form-group">
                                <label for="persons">Number of Persons *</label>
                                <select id="persons" name="persons" required>
                                    <option value="">Select...</option>
                                    <?php for ($i = 1; $i <= 20; $i++): ?>
                                        <option value="<?php echo $i; ?>"><?php echo $i; ?> Person<?php echo $i > 1 ? 's' : ''; ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>

                            <div class="form-group">
                                <label for="date">Date of Reservation *</label>
                                <input type="date" id="date" name="reservation_date" required min="<?php echo date('Y-m-d'); ?>">
                            </div>

                            <div class="form-group">
                                <label for="startTime">Start Time *</label>
                                <select id="startTime" name="startTime" required>
                                    <option value="">Choose start time...</option>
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
                                <div class="time-slot-legend">
                                    <span><span class="legend-available"></span> Available</span>
                                    <span><span class="legend-partial"></span> Partial</span>
                                    <span><span class="legend-booked"></span> Full</span>
                                </div>
                                <div id="bookedSlotsInfo" class="booked-slots-info"></div>
                            </div>

                            <div class="form-group">
                                <label for="endTime">End Time *</label>
                                <select id="endTime" name="endTime" required>
                                    <option value="">Choose end time...</option>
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

                            <div class="form-group full-width">
                                <label for="specialRequests">Special Requests (Optional)</label>
                                <textarea id="specialRequests" name="specialRequests" placeholder="Any special requirements or preferences..."></textarea>
                            </div>
                        </div>

                        <!-- Price Display -->
                        <div class="price-display">
                            <p><strong>Rate:</strong> ₱<span id="ratePerHour">0</span><span id="rateSuffix"> per hour</span></p>
                            <p><strong>Duration:</strong> <span id="duration">-</span> hour(s)</p>
                            <p><strong>Reservation Fee:</strong> ₱<span id="totalAmount">0</span></p>
                            <?php if (!empty($_SESSION['cart']) && isset($_GET['from_cart'])): ?>
                                <?php
                                $cartTotal = 0;
                                foreach ($_SESSION['cart'] as $item) {
                                    $cartTotal += $item['price'] * $item['quantity'];
                                }
                                ?>
                                <p><strong>Total Order:</strong> ₱<span id="cartTotal"><?php echo number_format($cartTotal, 0); ?></span></p>
                                <p class="total-price">Grand Total: ₱<span id="grandTotal" name="total_amount"><?php echo number_format($cartTotal, 0); ?></span></p>
                            <?php else: ?>
                                <p class="total-price">Total: ₱<span id="displayTotal">0</span></p>
                            <?php endif; ?>
                        </div>

                        <button type="submit" class="btn-primary" id="successModal">Place Reservation</button>

                        <!-- Hidden field for total amount -->
                        <input type="hidden" name="totalAmount" id="totalAmountInput" value="0">
                    </form>
                </div>

                <!-- Right Column: Google Maps Section -->
                <div class="map-section">
                    <h3><i class="fa-solid fa-location-dot"></i> Find Us Here</h3>
                    <iframe
                        src="https://www.google.com/maps/embed?pb=!4v1731740000000!6m8!1m7!1sCAoSLEFGMVFpcE1PWjNkdm5HMUJZb2Z1MHRmTUhsRGdYNzBnb1FjOEJqVkVZSWpI!2m2!1d14.0449448!2d121.1559532!3f0!4f0!5f0.7820865974627469"
                        allowfullscreen=""
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade">
                    </iframe>
                </div>
            </div>

            <!-- Payment Section Under Map -->
            <div class="payment-section" id="paymentSection">
                <div class="payment-modal-content">
                    <div class="payment-modal-header">
                        <h3>Complete Your Reservation</h3>
                        <p>Upload your payment proof to confirm your booking</p>
                        <button class="payment-modal-close" onclick="hidePaymentSection()">&times;</button>
                    </div>
                    <div class="payment-modal-body">
                        <div class="qr-payment-container">
                            <!-- Step 1: Reservation ID -->
                            <div class="payment-step">
                                <h4>
                                    <span class="step-number">1</span>
                                    Your Reservation ID
                                </h4>
                                <div id="reservationIdDisplay" style="background: rgba(212, 184, 150, 0.1); padding: 15px; border-radius: 10px; margin-top: 10px; text-align: center;">
                                    <p style="margin: 0; color: #666; font-size: 0.9rem;">Reservation ID:</p>
                                    <p style="margin: 5px 0 0; font-weight: 700; color: #d4b896; font-size: 1.3rem;" id="resId">-</p>
                                </div>
                            </div>

                            <!-- Step 2: Select Payment Method -->
                            <div class="payment-step">
                                <h4>
                                    <span class="step-number">2</span>
                                    Select Payment Method
                                </h4>
                                <button type="button" class="select-payment-btn" id="selectPaymentMethodBtn" onclick="showPaymentMethodsModalBooking()">
                                    <i class="fa-solid fa-credit-card"></i> Choose Payment Method
                                </button>

                                <div class="qr-code-box" id="qrCodeSection" style="display: none;">
                                    <h4 id="paymentMethodTitle" style="font-size: 1.1rem; margin-bottom: 10px;">Scan QR Code to Pay</h4>
                                    <img id="paymentQRCode" src="images/qrcode.png" alt="Payment QR Code">
                                    <p id="paymentInstructions" style="margin-top: 10px; color: #666; font-size: 0.9rem;">Scan this QR code using GCash to complete payment</p>
                                    <button type="button" class="select-payment-btn" style="margin-top: 15px;" onclick="showPaymentMethodsModalBooking()">
                                        <i class="fa-solid fa-repeat"></i> Change Payment Method
                                    </button>
                                </div>
                            </div>

                            <!-- Step 3: Enter Reference Number -->
                            <form id="paymentReferenceForm">
                                <div class="payment-step">
                                    <h4>
                                        <span class="step-number">3</span>
                                        <span id="referenceStepTitle">Enter Transaction Reference Number</span>
                                    </h4>
                                    <p style="color: #666; margin-bottom: 15px; font-size: 0.9rem;" id="referenceInstructionText">
                                        Please enter your transaction reference number after completing the payment
                                    </p>

                                    <div class="reference-input-wrapper">
                                        <label for="transactionReference" style="display: block; margin-bottom: 8px; font-weight: 600; color: #2c1810;">
                                            <span id="referenceLabel">Reference Number</span>
                                        </label>
                                        <input
                                            type="text"
                                            id="transactionReference"
                                            name="transactionReference"
                                            placeholder="Enter reference number"
                                            required
                                            style="width: 100%; padding: 12px 15px; border: 2px solid #e5d4b5; border-radius: 10px; font-size: 1rem; transition: all 0.3s ease;">
                                    </div>

                                    <button type="submit" class="btn-primary" id="submitPayment">
                                        <i class="fa-solid fa-check-circle"></i> Submit Payment Details
                                    </button>
                                </div>
                            </form>

                        </div>
                    </div>
                </div>
            </div>

            <!-- Design Under Image -->
            <div class="design-under-wrapper">
                <img src="images/design under.png" alt="Design">
            </div>
        </div>
    </div>

    <!-- Footer -->
    <footer class="footer-main">
        <div class="footer-container">
            <!-- Main Footer Content -->
            <div class="footer-grid">
                <!-- Brand Section -->
                <div class="footer-brand">
                    <div class="footer-logo-group">
                        <img src="images/logo.png" alt="The Malvar Bat Cave Cafe Logo">
                        <span class="footer-brand-name">The Malvar Bat<br>Cave Cafe</span>
                    </div>
                    <p class="footer-description">
                        The premier late-night study, social, and coffee spot near BatStateU Malvar Campus. Your sanctuary for exceptional brews and warm connections.
                    </p>
                </div>

                <!-- Quick Links -->
                <div class="footer-column">
                    <h3 class="footer-heading">Quick Links</h3>
                    <ul class="footer-links">
                        <li><a href="coffee-landing.php">Home</a></li>
                        <li><a href="special-menu.php">Menu</a></li>
                        <li><a href="booking.php">Booking</a></li>
                    </ul>
                </div>

                <!-- Information -->
                <div class="footer-column">
                    <h3 class="footer-heading">Information</h3>
                    <ul class="footer-links">
                        <li><a href="#" onclick="openAboutModal(event)">About Us</a></li>
                        <li><a href="#" onclick="openTermsModal(event)">Terms &amp; Conditions</a></li>
                        <li><a href="#" onclick="openFaqModal(event)">FAQs</a></li>
                        <li><a href="#" onclick="openPrivacyModal(event)">Privacy Policy</a></li>
                    </ul>
                </div>

                <!-- Contact -->
                <div class="footer-column">
                    <h3 class="footer-heading">Contact & Hours</h3>
                    <p class="footer-contact">📍 Malvar, Batangas State University Area</p>
                    <p class="footer-contact">📞 09636996688</p>
                    <p class="footer-contact">📧 info@malvarbatcavecafe.com</p>
                    <p class="footer-contact">⏰ Mon - Sun: 1:00 PM - 1:00 AM</p>
                </div>
            </div>

            <!-- Footer Divider -->
            <div class="footer-divider"></div>

            <!-- Bottom Section -->
            <div class="footer-bottom">
                <p class="footer-copyright">
                    © 2025 The Malvar Bat Cave Cafe. All rights reserved.
                </p>

                <!-- Social Links -->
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

    <script>
        document.getElementById("proofOfPayment").addEventListener("change", function() {
            const btn = document.getElementById("submitPayment");
            const fileName = document.getElementById("fileName");

            if (this.files.length > 0) {
                btn.disabled = false;
                fileName.textContent = this.files[0].name;
            } else {
                btn.disabled = true;
                fileName.textContent = "No file chosen";
            }
        });
    </script>



    <style>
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
            z-index: 10000;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.7);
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

        .reservation-id {
            background: #f9fafb;
            padding: 15px;
            border-radius: 10px;
            font-weight: 700;
            color: #d4b896;
            font-size: 18px;
            margin: 15px 0;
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

        body.dark-mode .reservation-id {
            background: #2f2015;
            color: #f4d7a1;
        }

        /* Receipt Modal Styles */
        .receipt-modal {
            display: none;
            position: fixed;
            z-index: 10001;
            inset: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.8);
            align-items: center;
            justify-content: center;
            animation: fadeIn 0.3s;
        }

        .receipt-modal.active {
            display: flex;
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

        .receipt-row.total-row {
            margin-top: 15px;
            padding-top: 15px;
            border-top: 2px solid #d4b896;
            font-size: 1.1rem;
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

        /* ===================================================
           ENHANCED RESPONSIVE STYLES FOR ALL MODALS
           ===================================================*/

        /* Global modal responsive improvements */
        @media (max-width: 768px) {

            /* Info Modal (About, Terms, Privacy, FAQ) */
            .info-modal-content {
                width: 95%;
                padding: 30px 20px;
                border-radius: 18px;
                max-height: 85vh;
            }

            .about-modal-content,
            .terms-modal-content,
            .privacy-modal-content {
                width: 95%;
                max-width: 95vw;
            }

            .info-modal-close {
                top: 12px;
                right: 15px;
                font-size: 28px;
            }

            .info-modal-logo {
                width: 60px;
                height: 60px;
            }

            .info-modal-header {
                margin-bottom: 20px;
            }

            .info-modal-header h2 {
                font-size: 20px;
                padding-right: 30px;
            }

            .info-modal-header p {
                font-size: 13px;
            }

            .about-modal-body p,
            .terms-modal-body p {
                font-size: 13px;
                line-height: 1.6;
            }

            .terms-modal-body h3 {
                font-size: 15px;
            }

            .privacy-header h1 {
                font-size: 22px;
            }

            .privacy-section h2 {
                font-size: 16px;
            }

            .privacy-section h3 {
                font-size: 14px;
            }

            .privacy-section p,
            .privacy-section ul {
                font-size: 13px;
            }

            .privacy-intro {
                padding: 12px;
                font-size: 13px;
            }

            .highlight-box,
            .contact-box {
                padding: 12px;
            }

            /* Success Modal */
            .success-modal .modal-content {
                padding: 35px 25px;
                max-width: 90%;
                border-radius: 16px;
            }

            .success-icon {
                font-size: 60px;
            }

            .success-modal h2 {
                font-size: 20px;
            }

            .success-modal p {
                font-size: 13px;
            }

            .reservation-id {
                font-size: 16px;
                padding: 12px;
            }

            .btn-close {
                padding: 10px 28px;
                font-size: 13px;
            }

            /* Receipt Modal */
            .receipt-modal-content {
                width: 95%;
                max-height: 85vh;
            }

            .receipt-header {
                padding: 20px 15px;
            }

            .receipt-logo {
                width: 60px;
                height: 60px;
            }

            .receipt-header h1 {
                font-size: 20px;
            }

            .receipt-header p {
                font-size: 11px;
            }

            .receipt-body {
                padding: 20px 15px;
            }

            .receipt-section h3 {
                font-size: 14px;
            }

            .receipt-row {
                font-size: 13px;
                flex-wrap: wrap;
                gap: 5px;
            }

            .receipt-row.total-row {
                font-size: 1rem;
            }

            .receipt-items-table th,
            .receipt-items-table td {
                padding: 8px 5px;
                font-size: 11px;
            }

            .receipt-total {
                padding: 12px 15px;
            }

            .receipt-total-row.grand {
                font-size: 18px;
            }

            .receipt-footer {
                padding: 15px;
            }

            .receipt-footer p {
                font-size: 12px;
            }

            .receipt-actions {
                flex-direction: column;
                padding: 15px;
                gap: 8px;
            }

            .btn-print {
                width: 100%;
                justify-content: center;
                padding: 12px 20px;
            }

            /* Payment Success Modal */
            .payment-success-content {
                padding: 35px 25px;
                max-width: 90%;
            }

            .payment-success-icon {
                width: 80px;
                height: 80px;
            }

            .payment-success-icon i {
                font-size: 40px;
            }

            .payment-success-content h2 {
                font-size: 20px;
            }

            .payment-success-content p {
                font-size: 13px;
            }

            /* Payment Method Modal */
            .payment-method-modal-content {
                padding: 30px 18px;
                width: 95%;
            }
        }

        @media (max-width: 480px) {

            /* Info Modal smaller screens */
            .info-modal-content {
                padding: 25px 15px;
                border-radius: 15px;
            }

            .info-modal-close {
                top: 10px;
                right: 12px;
                font-size: 26px;
            }

            .info-modal-logo {
                width: 50px;
                height: 50px;
            }

            .info-modal-header h2 {
                font-size: 18px;
            }

            .info-modal-header p {
                font-size: 12px;
            }

            .about-modal-body p,
            .terms-modal-body p {
                font-size: 12px;
            }

            .terms-modal-body h3 {
                font-size: 14px;
            }

            .privacy-header h1 {
                font-size: 18px;
            }

            .privacy-section h2 {
                font-size: 14px;
            }

            /* Success Modal smaller screens */
            .success-modal .modal-content {
                padding: 28px 18px;
            }

            .success-icon {
                font-size: 50px;
            }

            .success-modal h2 {
                font-size: 18px;
            }

            /* Receipt Modal smaller screens */
            .receipt-modal-content {
                border-radius: 12px;
            }

            .receipt-header {
                padding: 18px 12px;
            }

            .receipt-body {
                padding: 15px 12px;
            }

            .receipt-items-table {
                display: block;
                overflow-x: auto;
            }

            /* Payment Success smaller screens */
            .payment-success-content {
                padding: 28px 18px;
            }

            .payment-success-icon {
                width: 70px;
                height: 70px;
                margin-bottom: 20px;
            }

            .payment-success-icon i {
                font-size: 35px;
            }

            .payment-success-content h2 {
                font-size: 18px;
            }
        }

        @media (max-width: 375px) {
            .info-modal-content {
                padding: 20px 12px;
            }

            .info-modal-header h2 {
                font-size: 16px;
            }

            .success-modal .modal-content {
                padding: 22px 15px;
            }

            .success-icon {
                font-size: 45px;
            }

            .payment-success-content {
                padding: 22px 15px;
            }
        }

        /* Footer responsive styles for booking page */
        @media (max-width: 768px) {
            .footer-main {
                padding: 30px 15px 20px;
            }

            .footer-grid {
                grid-template-columns: 1fr;
                gap: 25px;
                text-align: center;
            }

            .footer-brand {
                text-align: center;
            }

            .footer-logo-group {
                justify-content: center;
            }

            .footer-column {
                text-align: center;
            }

            .footer-links {
                display: flex;
                flex-direction: column;
                align-items: center;
            }

            .footer-bottom {
                flex-direction: column;
                gap: 15px;
                text-align: center;
            }

            .footer-social {
                justify-content: center;
            }

            .footer-copyright {
                font-size: 12px;
            }
        }

        @media (max-width: 480px) {
            .footer-main {
                padding: 25px 12px 15px;
            }

            .footer-brand-name {
                font-size: 14px;
            }

            .footer-description {
                font-size: 13px;
            }

            .footer-heading {
                font-size: 16px;
            }

            .footer-links a {
                font-size: 13px;
            }

            .footer-contact {
                font-size: 13px;
            }
        }
    </style>

    <!-- Payment Success Modal -->
    <div class="payment-success-modal" id="paymentSuccessModal">
        <div class="payment-success-content">
            <div class="payment-success-icon">
                <i class="fa-solid fa-check"></i>
            </div>
            <h2>Payment successful</h2>
            <p>Your reservation has been confirmed</p>
        </div>
    </div>

    <!-- Payment Method Selection Modal for Booking -->
    <div class="payment-method-modal" id="paymentMethodModalBooking">
        <div class="modal-content payment-method-modal-content">
            <button class="modal-close" onclick="closePaymentMethodModalBooking()">&times;</button>
            <div class="modal-header">
                <h2>Select Payment Method</h2>
                <p>Choose your preferred e-wallet or payment option</p>
            </div>
            <div class="payment-methods">
                <button class="payment-method-btn" onclick="selectPaymentMethodBooking('gcash', 'GCash', 'images/qrcode.png', 'Scan this QR code using GCash to complete payment')">
                    <div class="payment-method-icon">
                        <i class="fas fa-wallet"></i>
                    </div>
                    <div class="payment-method-info">
                        <h3>GCash</h3>
                        <p>Fast & secure mobile payment</p>
                    </div>
                    <i class="fas fa-chevron-right"></i>
                </button>

                <button class="payment-method-btn" onclick="selectPaymentMethodBooking('maya', 'Maya', 'images/maya.jpeg', 'Scan this QR code using Maya to complete payment')">
                    <div class="payment-method-icon">
                        <i class="fas fa-credit-card"></i>
                    </div>
                    <div class="payment-method-info">
                        <h3>Maya</h3>
                        <p>Digital wallet & payment platform</p>
                    </div>
                    <i class="fas fa-chevron-right"></i>
                </button>

                <button class="payment-method-btn" onclick="selectPaymentMethodBooking('bank', 'Bank Transfer','images/bpi.png' , 'Please contact us for bank transfer details')">
                    <div class="payment-method-icon">
                        <i class="fas fa-university"></i>
                    </div>
                    <div class="payment-method-info">
                        <h3>Bank Transfer</h3>
                        <p>Direct bank account transfer</p>
                    </div>
                    <i class="fas fa-chevron-right"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- Success Modal -->
    <div class="success-modal" id="successModal">
        <div class="modal-content">
            <div class="success-icon">
                <i class="fa-solid fa-circle-check"></i>
            </div>
            <h2>Reservation Confirmed!</h2>
            <p>Thank you for your reservation. A confirmation receipt has been sent to your email.</p>
            <div class="reservation-id" id="modalReservationId">TMBC-XXXXXX</div>
            <p style="font-size: 0.9rem; color: #888;">
                Please check your email for complete details.
            </p>
            <button class="btn-close" onclick="closeModal()">Close</button>
        </div>
    </div>

    <!-- Receipt Modal -->
    <div class="receipt-modal" id="receiptModal">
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

    <script>
        let currentReservationId = '';

        // Validate full name input in real-time
        document.getElementById('fullName').addEventListener('input', function(e) {
            const value = e.target.value;
            const hasNumbers = /\d/.test(value);

            if (hasNumbers) {
                e.target.setCustomValidity('Full name cannot contain numbers');
                e.target.style.borderColor = '#dc3545';
            } else {
                e.target.setCustomValidity('');
                e.target.style.borderColor = '';
            }
        });

        // Handle form submission
        document.getElementById('bookingForm').addEventListener('submit', async function(e) {
            e.preventDefault();

            // Validate full name before submission
            const fullName = document.getElementById('fullName').value;
            if (/\d/.test(fullName)) {
                alert('Full name cannot contain numbers. Please enter letters only.');
                return;
            }

            // Validate time slot availability
            if (!validateTimeSlot()) {
                return;
            }

            const formData = new FormData(this);

            try {
                const response = await fetch('booking.php', {
                    method: 'POST',
                    body: formData
                });

                const result = await response.json();

                if (result.success) {
                    currentReservationId = result.reservation_id;
                    document.getElementById('resId').textContent = currentReservationId;
                    document.getElementById('modalReservationId').textContent = currentReservationId;

                    // Show success popup
                    document.getElementById('successModal').classList.add('active');
                    document.body.style.overflow = 'hidden';

                    // After 0.5 seconds, hide popup and show payment section
                    setTimeout(() => {
                        document.getElementById('successModal').classList.remove('active');
                        document.body.style.overflow = 'auto';

                        // Show payment section and scroll to it
                        const paymentSection = document.getElementById('paymentSection');
                        paymentSection.classList.add('active');
                        paymentSection.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                    }, 500);
                } else {
                    alert(result.message);
                }
            } catch (error) {
                alert('An error occurred. Please try again.');
                console.error('Error:', error);
            }
        });

        // Handle payment reference form submission
        document.getElementById('paymentReferenceForm').addEventListener('submit', async function(e) {
            e.preventDefault();

            const referenceInput = document.getElementById('transactionReference');
            const referenceNumber = referenceInput.value.trim();

            if (!referenceNumber) {
                alert('Please enter a transaction reference number');
                return;
            }

            const submitBtn = document.getElementById('submitPayment');
            const formData = new FormData();
            formData.append('transaction_reference', referenceNumber);
            formData.append('reservation_id', currentReservationId);
            formData.append('payment_method', document.getElementById('paymentMethodInputBooking')?.value || 'gcash');

            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Submitting...';

            try {
                const response = await fetch('upload_payment.php', {
                    method: 'POST',
                    body: formData
                });

                const responseText = await response.text();
                console.log('Raw response:', responseText);

                let result;
                try {
                    result = JSON.parse(responseText);
                } catch (parseError) {
                    console.error('JSON Parse Error:', parseError);
                    alert('Server returned invalid response. Check console for details.');
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fa-solid fa-check-circle"></i> Submit Payment Details';
                    return;
                }

                console.log('Parsed result:', result);

                if (result.success) {
                    console.log('Reservation data:', result.reservation_data);

                    // Clear cart from UI if it was cleared on server
                    if (result.cart_cleared) {
                        clearCartUI();
                    }

                    // Show success modal first
                    const successModal = document.getElementById('paymentSuccessModal');
                    if (successModal) {
                        successModal.classList.add('active');
                        document.body.style.overflow = 'hidden';
                        console.log('Payment success modal shown');
                    } else {
                        console.error('paymentSuccessModal element not found');
                    }

                    // After 2 seconds, hide success modal and show receipt
                    setTimeout(() => {
                        console.log('Timeout triggered - hiding success modal');
                        if (successModal) {
                            successModal.classList.remove('active');
                        }
                        document.body.style.overflow = 'auto';

                        // Generate and show receipt
                        if (result.reservation_data) {
                            console.log('Calling generateReceipt with:', result.reservation_data);
                            try {
                                generateReceipt(result.reservation_data);
                                console.log('Receipt generated successfully');
                            } catch (receiptError) {
                                console.error('Error generating receipt:', receiptError);
                                alert('Error displaying receipt: ' + receiptError.message);
                            }
                        } else {
                            console.error('No reservation_data in response');
                            alert('Receipt data not available.');
                        }
                    }, 2000);
                } else {
                    alert(result.message);
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fa-solid fa-check-circle"></i> Submit Payment Details';
                }
            } catch (error) {
                alert('An error occurred. Please try again.');
                console.error('Error:', error);
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fa-solid fa-check-circle"></i> Submit Payment Details';
            }
        });

        // Generate receipt function
        function generateReceipt(reservation) {
            console.log('generateReceipt called with:', reservation);

            const receiptBody = document.getElementById('receiptBody');
            if (!receiptBody) {
                console.error('receiptBody element not found');
                alert('Error: Receipt body element not found');
                return;
            }

            const now = new Date();

            // Format date - handle potential null/undefined
            let formattedDate = 'N/A';
            if (reservation.reservation_date) {
                const resDate = new Date(reservation.reservation_date);
                formattedDate = resDate.toLocaleDateString('en-US', {
                    year: 'numeric',
                    month: 'long',
                    day: 'numeric'
                });
            }

            // Calculate duration - handle potential null/undefined
            const startTime = reservation.start_time || '00:00';
            const endTime = reservation.end_time || '00:00';
            const start = parseInt(startTime.split(':')[0]) || 0;
            const end = parseInt(endTime.split(':')[0]) || 0;
            const duration = end > start ? end - start : (24 - start) + end;

            // Format payment method
            const paymentMethodDisplay = reservation.payment_method ?
                reservation.payment_method.charAt(0).toUpperCase() + reservation.payment_method.slice(1) :
                'Pending';

            receiptBody.innerHTML = `
                <div class="receipt-section">
                    <h3>Reservation Details</h3>
                    <div class="receipt-row">
                        <span>Reservation ID:</span>
                        <strong>${reservation.reservation_ID}</strong>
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
                        <span>${reservation.full_name}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Email:</span>
                        <span>${reservation.email}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Number of Persons:</span>
                        <span>${reservation.person_count}</span>
                    </div>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Booking Information</h3>
                    <div class="receipt-row">
                        <span>Type:</span>
                        <span>${reservation.reservation_type}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Reservation Date:</span>
                        <span>${formattedDate}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Start Time:</span>
                        <span>${formatTime(startTime)}</span>
                    </div>
                    <div class="receipt-row">
                        <span>End Time:</span>
                        <span>${formatTime(endTime)}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Duration:</span>
                        <span>${duration} hour(s)</span>
                    </div>
                    ${reservation.special_request ? `
                    <div class="receipt-row">
                        <span>Special Requests:</span>
                        <span>${reservation.special_request}</span>
                    </div>
                    ` : ''}
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Order Items</h3>
                    ${generateOrderItemsTable(reservation)}
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-section">
                    <h3>Payment Information</h3>
                    <div class="receipt-row">
                        <span>Payment Method:</span>
                        <span>${paymentMethodDisplay}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Reference Number:</span>
                        <span>${reservation.referenceNUM || 'N/A'}</span>
                    </div>
                    <div class="receipt-row total-row">
                        <span><strong>Total Amount:</strong></span>
                        <strong style="font-size: 1.3rem; color: #d4b896;">₱${parseFloat(reservation.total_amount).toFixed(2)}</strong>
                    </div>
                </div>
            `;

            // Show the receipt modal
            document.getElementById('receiptModal').classList.add('active');
            document.body.style.overflow = 'hidden';
        }

        // Helper function to format time
        function formatTime(time) {
            const [hours, minutes] = time.split(':');
            const hour = parseInt(hours);
            const ampm = hour >= 12 ? 'PM' : 'AM';
            const displayHour = hour % 12 || 12;
            return `${displayHour}:${minutes} ${ampm}`;
        }

        // Helper function to generate order items table for receipt
        function generateOrderItemsTable(reservation) {
            // Check if there are any items
            if (!reservation.item_name || reservation.item_name === null || reservation.item_name === '') {
                return `
                    <table class="receipt-items-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Qty</th>
                                <th>Price</th>
                                <th>Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td colspan="4" style="text-align: center; color: #888;">No items ordered</td>
                            </tr>
                        </tbody>
                    </table>
                    <div class="receipt-row" style="margin-top: 10px;">
                        <span>Total Quantity:</span>
                        <span>0</span>
                    </div>
                    <div class="receipt-row">
                        <span>Order Total:</span>
                        <span>₱0.00</span>
                    </div>
                `;
            }

            // Parse comma-separated values - convert to string first in case they're numbers
            // Debug: log the raw values
            console.log('Raw item_name:', reservation.item_name);
            console.log('Raw item_qty:', reservation.item_qty);
            console.log('Raw item_price:', reservation.item_price);

            const names = String(reservation.item_name).split(', ');

            // Handle qty - could be a single number or comma-separated string
            let qtys = [];
            if (reservation.item_qty !== null && reservation.item_qty !== undefined) {
                const qtyStr = String(reservation.item_qty);
                // Check if it contains commas
                if (qtyStr.includes(',')) {
                    qtys = qtyStr.split(', ').map(q => q.trim());
                } else {
                    // Single value - apply to first item, or it might be stored differently
                    // If we have multiple names but single qty, try to parse as array
                    qtys = qtyStr.split(',').map(q => q.trim());
                }
            }

            // Handle prices - could be a single number or comma-separated string  
            let prices = [];
            if (reservation.item_price !== null && reservation.item_price !== undefined) {
                const priceStr = String(reservation.item_price);
                // Check if it contains commas
                if (priceStr.includes(',')) {
                    prices = priceStr.split(', ').map(p => p.trim());
                } else {
                    // Single value
                    prices = priceStr.split(',').map(p => p.trim());
                }
            }

            console.log('Parsed names:', names);
            console.log('Parsed qtys:', qtys);
            console.log('Parsed prices:', prices);

            let tableRows = '';
            let totalQty = 0;
            let orderTotal = 0;

            // Check if we have matching data for all items
            const hasCompleteData = names.length === qtys.length && names.length === prices.length;

            if (!hasCompleteData) {
                console.warn('Item data mismatch - names:', names.length, 'qtys:', qtys.length, 'prices:', prices.length);
            }

            for (let i = 0; i < names.length; i++) {
                const name = names[i] || '';
                // If data is incomplete, try to use the single value or default to 1
                let qty = 1; // Default to 1 if no qty data
                let price = 0;

                if (qtys.length === names.length) {
                    qty = parseInt(qtys[i]) || 1;
                } else if (qtys.length === 1 && i === 0) {
                    // Only one qty value exists, apply to first item
                    qty = parseInt(qtys[0]) || 1;
                } else if (qtys.length > 0) {
                    // Try to get any available qty
                    qty = parseInt(qtys[i] || qtys[0]) || 1;
                }

                if (prices.length === names.length) {
                    price = parseFloat(prices[i]) || 0;
                } else if (prices.length === 1 && i === 0) {
                    // Only one price value exists, apply to first item
                    price = parseFloat(prices[0]) || 0;
                } else if (prices.length > 0) {
                    // Try to get any available price
                    price = parseFloat(prices[i] || prices[0]) || 0;
                }

                const subtotal = qty * price;

                totalQty += qty;
                orderTotal += subtotal;

                tableRows += `
                    <tr>
                        <td>${name}</td>
                        <td>${qty}</td>
                        <td>₱${price.toFixed(2)}</td>
                        <td>₱${subtotal.toFixed(2)}</td>
                    </tr>
                `;
            }

            // If orderTotal is 0 but we have a total_amount in reservation, use that
            if (orderTotal === 0 && reservation.total_amount > 0) {
                // Calculate estimated per-item distribution
                const estimatedPerItem = parseFloat(reservation.total_amount) / names.length;
                orderTotal = parseFloat(reservation.total_amount);
                totalQty = names.length;

                // Regenerate table with estimated values
                tableRows = '';
                for (let i = 0; i < names.length; i++) {
                    tableRows += `
                        <tr>
                            <td>${names[i]}</td>
                            <td>1</td>
                            <td>-</td>
                            <td>-</td>
                        </tr>
                    `;
                }
            }

            return `
                <table class="receipt-items-table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Qty</th>
                            <th>Price</th>
                            <th>Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${tableRows}
                    </tbody>
                </table>
                <div class="receipt-row" style="margin-top: 10px;">
                    <span>Total Quantity:</span>
                    <span>${totalQty}</span>
                </div>
                <div class="receipt-row">
                    <span>Order Total:</span>
                    <strong style="color: #d4b896;">₱${orderTotal.toFixed(2)}</strong>
                </div>
            `;
        }

        // Show receipt function
        function showReceipt(booking) {
            const receiptBody = document.getElementById('receiptBody');
            const now = new Date();

            let itemsHTML = '';
            if (booking.cart_items && booking.cart_items.length > 0) {
                itemsHTML = `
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
                                ${booking.cart_items.map(item => `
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
                `;
            }

            receiptBody.innerHTML = `
                <div class="receipt-section">
                    <h3>Receipt Information</h3>
                    <div class="receipt-row">
                        <span>Receipt Number:</span>
                        <strong>${booking.reservation_id}</strong>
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
                        <span>${document.getElementById('paymentMethodInputBooking')?.value.toUpperCase() || 'GCASH'}</span>
                    </div>
                </div>
                
                <div class="receipt-section">
                    <h3>Customer Information</h3>
                    <div class="receipt-row">
                        <span>Name:</span>
                        <span>${booking.full_name}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Email:</span>
                        <span>${booking.email}</span>
                    </div>
                </div>
                
                <div class="receipt-section">
                    <h3>Reservation Details</h3>
                    <div class="receipt-row">
                        <span>Type:</span>
                        <span>${booking.reservation_type}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Date:</span>
                        <span>${new Date(booking.date).toLocaleDateString('en-US', { 
                            year: 'numeric', 
                            month: 'long', 
                            day: 'numeric'
                        })}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Time:</span>
                        <span>${booking.start_time} - ${booking.end_time}</span>
                    </div>
                    <div class="receipt-row">
                        <span>Duration:</span>
                        <span>${booking.hours} hour(s)</span>
                    </div>
                    <div class="receipt-row">
                        <span>Number of Persons:</span>
                        <span>${booking.persons}</span>
                    </div>
                    ${booking.special_requests ? `
                    <div class="receipt-row">
                        <span>Special Requests:</span>
                        <span>${booking.special_requests}</span>
                    </div>
                    ` : ''}
                </div>
                
                ${itemsHTML}
                
                <div class="receipt-total">
                    <div class="receipt-total-row">
                        <span>Reservation Fee:</span>
                        <span>₱${parseFloat(booking.total_amount).toFixed(2)}</span>
                    </div>
                    ${booking.cart_total > 0 ? `
                    <div class="receipt-total-row">
                        <span>Orders Total:</span>
                        <span>₱${parseFloat(booking.cart_total).toFixed(2)}</span>
                    </div>
                    <div class="receipt-total-row grand">
                        <span>Grand Total:</span>
                        <span>₱${parseFloat(booking.grand_total).toFixed(2)}</span>
                    </div>
                    ` : `
                    <div class="receipt-total-row grand">
                        <span>Total Amount:</span>
                        <span>₱${parseFloat(booking.total_amount).toFixed(2)}</span>
                    </div>
                    `}
                </div>
            `;

            document.getElementById('receiptModal').classList.add('active');
        }

        function closeReceiptModal() {
            document.getElementById('receiptModal').classList.remove('active');
            window.location.href = 'coffee-landing.php';
        }

        function printReceipt() {
            window.print();
        }

        // Payment Method Functions
        function showPaymentMethodsModalBooking() {
            const modal = document.getElementById('paymentMethodModalBooking');
            if (modal) {
                modal.classList.add('active');
                document.body.style.overflow = 'hidden';
            }
        }

        function closePaymentMethodModalBooking() {
            const modal = document.getElementById('paymentMethodModalBooking');
            if (modal) {
                modal.classList.remove('active');
                document.body.style.overflow = 'auto';
            }
        }

        function selectPaymentMethodBooking(method, methodName, qrCode, instructions) {
            // Create hidden input if it doesn't exist
            let input = document.getElementById('paymentMethodInputBooking');
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.id = 'paymentMethodInputBooking';
                document.body.appendChild(input);
            }
            input.value = method;

            // Update the payment section
            document.getElementById('paymentMethodTitle').textContent = methodName + ' Payment';
            document.getElementById('paymentQRCode').src = qrCode;
            document.getElementById('paymentInstructions').textContent = instructions;

            // Update Step 3 text based on payment method
            updateReferenceFieldLabels(method, methodName);

            // Close the modal
            closePaymentMethodModalBooking();

            // Show the QR code section
            const qrSection = document.getElementById('qrCodeSection');
            if (qrSection) {
                qrSection.style.display = 'block';
            }

            // Hide button
            const selectBtn = document.getElementById('selectPaymentMethodBtn');
            if (selectBtn) {
                selectBtn.style.display = 'none';
            }
        }

        function updateReferenceFieldLabels(method, methodName) {
            const stepTitle = document.getElementById('referenceStepTitle');
            const instructionText = document.getElementById('referenceInstructionText');
            const referenceLabel = document.getElementById('referenceLabel');
            const referenceInput = document.getElementById('transactionReference');

            if (method === 'gcash') {
                stepTitle.textContent = 'Enter GCash Reference Number';
                instructionText.textContent = 'Please enter your GCash reference number after completing the payment';
                referenceLabel.textContent = 'GCash Reference Number';
                referenceInput.placeholder = 'e.g., 1234567890123';
            } else if (method === 'maya') {
                stepTitle.textContent = 'Enter Maya Reference Number';
                instructionText.textContent = 'Please enter your Maya transaction reference number after completing the payment';
                referenceLabel.textContent = 'Maya Reference Number';
                referenceInput.placeholder = 'e.g., MAYA1234567890';
            } else if (method === 'bank_transfer') {
                stepTitle.textContent = 'Enter Bank Transfer Reference Number';
                instructionText.textContent = 'Please enter your bank transfer reference number after completing the payment';
                referenceLabel.textContent = 'Bank Transfer Reference Number';
                referenceInput.placeholder = 'e.g., BT1234567890';
            } else {
                stepTitle.textContent = 'Enter Transaction Reference Number';
                instructionText.textContent = 'Please enter your transaction reference number after completing the payment';
                referenceLabel.textContent = 'Reference Number';
                referenceInput.placeholder = 'Enter reference number';
            }
        }

        // Close payment method modal when clicking outside
        document.getElementById('paymentMethodModalBooking')?.addEventListener('click', function(event) {
            if (event.target === this) {
                closePaymentMethodModalBooking();
            }
        });

        function closeModal() {
            document.getElementById('successModal').classList.remove('active');
            window.location.href = 'coffee-landing.php';
        }

        function hidePaymentSection() {
            document.getElementById('paymentSection').classList.remove('active');
        }



        // Calculate duration and total price
        // Calculate duration and total price
        function calculatePrice() {
            // Get inputs
            const reservationType = document.getElementById('reservationType').value;
            const startTime = document.getElementById('startTime').value;
            const endTime = document.getElementById('endTime').value;
            // Default to 0 if persons field doesn't exist or is empty
            const personsInput = document.getElementById('persons');
            const persons = personsInput ? (parseInt(personsInput.value) || 0) : 0;

            // 1. Determine Rate based on Type
            let rate = 0;
            let isPerHead = false;

            if (reservationType === 'Studying') {
                rate = 50; // 50 per head per hour
                isPerHead = true;
            } else if (reservationType === 'Event') {
                rate = 1000; // 1000 per hour (venue rate)
                isPerHead = false;
            }

            // Update the Rate display in HTML
            const rateDisplay = document.getElementById('ratePerHour');
            const suffixDisplay = document.getElementById('rateSuffix');

            if (rateDisplay) {
                rateDisplay.textContent = rate.toLocaleString(); // Adds comma for 1,000
            }
            if (suffixDisplay) {
                suffixDisplay.textContent = isPerHead ? " per head/hour" : " per hour";
            }

            // 2. Calculate Total
            if (startTime && endTime) {
                const start = parseInt(startTime.split(':')[0]);
                const end = parseInt(endTime.split(':')[0]);

                let hours;
                if (end <= start) {
                    hours = (24 - start) + end; // Crossing midnight
                } else {
                    hours = end - start;
                }

                if (hours <= 0) {
                    document.getElementById('duration').textContent = '-';
                    document.getElementById('totalAmount').textContent = '0';
                    return;
                }

                let total = 0;

                if (reservationType === 'Studying') {
                    // Studying formula: Rate x Hours x Persons
                    if (persons > 0) {
                        total = rate * hours * persons;
                    } else {
                        total = 0; // Needs person count
                    }
                } else if (reservationType === 'Event') {
                    // Event formula: Rate x Hours
                    total = rate * hours;
                }

                document.getElementById('duration').textContent = hours;
                document.getElementById('totalAmount').textContent = total.toLocaleString();

                // Update grand total if cart exists
                const cartTotalElement = document.getElementById('cartTotal');
                const grandTotalElement = document.getElementById('grandTotal');
                const displayTotalElement = document.getElementById('displayTotal');

                let finalTotal = total;

                if (cartTotalElement && grandTotalElement) {
                    // Has cart - calculate grand total
                    const cartTotal = parseInt(cartTotalElement.textContent.replace(/,/g, '')) || 0;
                    const grandTotal = total + cartTotal;
                    grandTotalElement.textContent = grandTotal.toLocaleString();
                    finalTotal = grandTotal;
                } else if (displayTotalElement) {
                    // No cart - just show reservation total
                    displayTotalElement.textContent = total.toLocaleString();
                }

                // Update hidden input field with final total (grand total if cart exists, otherwise reservation fee)
                const totalAmountInput = document.getElementById('totalAmountInput');
                if (totalAmountInput) {
                    totalAmountInput.value = finalTotal;
                }
            } else {
                document.getElementById('duration').textContent = '-';
                document.getElementById('totalAmount').textContent = '0';

                const displayTotalElement = document.getElementById('displayTotal');
                const grandTotalElement = document.getElementById('grandTotal');
                const totalAmountInput = document.getElementById('totalAmountInput');

                if (displayTotalElement) {
                    displayTotalElement.textContent = '0';
                }
                if (grandTotalElement) {
                    const cartTotalElement = document.getElementById('cartTotal');
                    const cartTotal = cartTotalElement ? (parseInt(cartTotalElement.textContent.replace(/,/g, '')) || 0) : 0;
                    grandTotalElement.textContent = cartTotal.toLocaleString();
                    if (totalAmountInput) {
                        totalAmountInput.value = cartTotal;
                    }
                } else if (totalAmountInput) {
                    totalAmountInput.value = 0;
                }
            }
        }

        // Function to update end time options based on start time
        function updateEndTimeOptions() {
            const startTimeSelect = document.getElementById('startTime');
            const endTimeSelect = document.getElementById('endTime');

            if (!startTimeSelect || !endTimeSelect) return;

            const startTime = startTimeSelect.value;
            if (!startTime) {
                // No start time selected, show all end times
                Array.from(endTimeSelect.options).forEach(option => {
                    if (option.value) {
                        option.disabled = false;
                    }
                });
                return;
            }

            const startHour = parseInt(startTime.split(':')[0]);

            // Cafe hours: 1:00 PM (13:00) to 1:00 AM (01:00)
            // Valid hours: 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 0, 1
            Array.from(endTimeSelect.options).forEach(option => {
                if (option.value) {
                    const endHour = parseInt(option.value.split(':')[0]);

                    // Disable if end time is not after start time
                    if (startHour >= 13) {
                        // Start time is PM (13:00-23:00)
                        if (endHour >= 13) {
                            // End time is also PM - must be after start
                            option.disabled = endHour <= startHour;
                        } else if (endHour >= 0 && endHour <= 1) {
                            // End time is AM (crossing midnight) - always valid
                            option.disabled = false;
                        } else {
                            // End time is outside operating hours
                            option.disabled = true;
                        }
                    } else if (startHour >= 0 && startHour <= 1) {
                        // Start time is AM (00:00-01:00)
                        if (endHour >= 0 && endHour <= 1) {
                            // End time is also AM - must be after start
                            option.disabled = endHour <= startHour;
                        } else {
                            // End time is PM - not valid (can't go from AM to PM next day)
                            option.disabled = true;
                        }
                    }
                }
            });

            // If current end time is now disabled, clear it
            if (endTimeSelect.value) {
                const selectedOption = Array.from(endTimeSelect.options).find(opt => opt.value === endTimeSelect.value);
                if (selectedOption && selectedOption.disabled) {
                    endTimeSelect.value = '';
                    calculatePrice();
                }
            }
        }

        // Function to update available times based on selected date
        function updateAvailableTimes() {
            const dateInput = document.getElementById('date');
            const startTimeSelect = document.getElementById('startTime');
            const endTimeSelect = document.getElementById('endTime');
            const reservationType = document.getElementById('reservationType');

            if (!dateInput || !startTimeSelect || !endTimeSelect) return;

            const selectedDate = new Date(dateInput.value);
            const today = new Date();
            const now = new Date();
            today.setHours(0, 0, 0, 0);
            selectedDate.setHours(0, 0, 0, 0);

            // Check if selected date is today
            const isToday = selectedDate.getTime() === today.getTime();

            if (isToday) {
                const currentHour = now.getHours();
                const currentMinute = now.getMinutes();

                // Cafe operates 1PM (13:00) to 1AM (01:00)
                // Disable past times and times that have already passed
                Array.from(startTimeSelect.options).forEach(option => {
                    if (option.value) {
                        const optionHour = parseInt(option.value.split(':')[0]);

                        // For PM hours (13-23): disable if current hour >= option hour
                        // For AM hours (00-01): these are technically "tomorrow" so they're available today
                        if (optionHour >= 13 && optionHour <= 23) {
                            // PM hours - disable if already passed or currently at that hour
                            option.disabled = currentHour >= optionHour;
                        } else if (optionHour >= 0 && optionHour <= 1) {
                            // AM hours (00:00, 01:00) - only available if it's still before midnight
                            // If current hour is PM (13-23), AM slots are still available
                            // If current hour is AM and past these times, disable them
                            if (currentHour >= 0 && currentHour <= 1) {
                                option.disabled = currentHour >= optionHour;
                            } else {
                                // It's PM, so AM slots are for later tonight - still available
                                option.disabled = false;
                            }
                        }

                        // Add visual indicator for disabled past times
                        if (option.disabled && !option.classList.contains('booked-slot')) {
                            option.style.color = '#9ca3af';
                        }
                    }
                });

                // If current start time is now disabled (past), clear it
                if (startTimeSelect.value) {
                    const selectedOption = startTimeSelect.options[startTimeSelect.selectedIndex];
                    if (selectedOption && selectedOption.disabled) {
                        startTimeSelect.value = '';
                        endTimeSelect.value = '';
                        calculatePrice();
                    }
                }
            } else {
                // Enable all times for future dates (will be re-evaluated by markBookedSlots)
                Array.from(startTimeSelect.options).forEach(option => {
                    if (option.value) {
                        option.disabled = false;
                        option.style.color = '';
                    }
                });
            }

            // Update end time options based on start time
            updateEndTimeOptions();

            // Fetch and mark booked slots for the selected date
            if (dateInput.value) {
                fetchBookedSlots(dateInput.value, reservationType.value);
            }
        }

        // Store booked slots globally
        let bookedSlots = [];
        let slotCapacity = 20; // Default capacity for Studying
        let blockedStartTimes = []; // For Event type - blocked start times
        let blockedEndTimes = []; // For Event type - blocked end times

        // Function to fetch booked time slots from the server
        function fetchBookedSlots(date, type = 'Studying') {
            fetch(`booking.php?action=get_booked_slots&date=${date}&type=${encodeURIComponent(type)}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        bookedSlots = data.booked_slots;
                        slotCapacity = data.capacity || 20;
                        blockedStartTimes = data.blocked_start_times || [];
                        blockedEndTimes = data.blocked_end_times || [];
                        console.log('Blocked start times:', blockedStartTimes);
                        console.log('Blocked end times:', blockedEndTimes);
                        markBookedSlots();
                        updateBookedSlotsInfo();
                    }
                })
                .catch(error => {
                    console.error('Error fetching booked slots:', error);
                });
        }

        // Update the booked slots info display
        function updateBookedSlotsInfo() {
            const infoDiv = document.getElementById('bookedSlotsInfo');
            const reservationType = document.getElementById('reservationType').value;

            if (!infoDiv) return;

            const fullSlots = bookedSlots.filter(s => s.is_full).length;
            const partialSlots = bookedSlots.filter(s => !s.is_full && (s.current_persons > 0 || s.current_count > 0));

            if (reservationType === 'Studying') {
                let infoText = '';

                // Show Event-blocked slots first
                if (blockedStartTimes.length > 0) {
                    infoText = `<i class="fa-solid fa-circle-info"></i> ${blockedStartTimes.length} time slot(s) unavailable due to Event reservation.`;
                }

                if (fullSlots > 0) {
                    infoText += infoText ? '<br>' : '';
                    infoText += `<i class="fa-solid fa-circle-info"></i> ${fullSlots} time slot(s) at full capacity (${slotCapacity} persons max).`;
                }
                if (partialSlots.length > 0) {
                    const partialInfo = partialSlots.map(s => {
                        const startHour = parseInt(s.start_time.split(':')[0]);
                        const displayHour = startHour % 12 || 12;
                        const ampm = startHour >= 12 ? 'PM' : 'AM';
                        return `${displayHour}${ampm}: ${s.remaining_capacity} spots left`;
                    }).join(', ');
                    infoText += infoText ? '<br>' : '<i class="fa-solid fa-circle-info"></i> ';
                    infoText += `Partially booked: ${partialInfo}`;
                }
                infoDiv.innerHTML = infoText;
                infoDiv.style.display = infoText ? 'block' : 'none';
            } else {
                // For Event type - show info about blocked time slots
                let blockedCount = blockedStartTimes.length;
                if (blockedCount > 0) {
                    infoDiv.innerHTML = `<i class="fa-solid fa-circle-info"></i> ${blockedCount} time slot(s) unavailable due to existing reservations.`;
                    infoDiv.style.display = 'block';
                } else if (bookedSlots.length > 0) {
                    infoDiv.innerHTML = `<i class="fa-solid fa-circle-info"></i> ${bookedSlots.length} existing reservation(s) on this date.`;
                    infoDiv.style.display = 'block';
                } else {
                    infoDiv.style.display = 'none';
                }
            }
        }

        // Function to check if a time slot is full (capacity-based)
        function isTimeSlotFull(startHour, endHour) {
            const reservationType = document.getElementById('reservationType').value;

            // For Event type: check if any time in the range is blocked
            if (reservationType === 'Event') {
                const startTimeStr = (startHour < 10 ? '0' : '') + startHour + ':00';
                const endTimeStr = (endHour < 10 ? '0' : '') + endHour + ':00';

                // Check if start or end time is in blocked lists
                if (blockedStartTimes.includes(startTimeStr) || blockedEndTimes.includes(endTimeStr)) {
                    return true;
                }

                // Also check if any time within the range is blocked
                let currentHour = startHour;
                while (currentHour !== endHour) {
                    const timeStr = (currentHour < 10 ? '0' : '') + currentHour + ':00';
                    if (blockedStartTimes.includes(timeStr)) {
                        return true;
                    }
                    currentHour = (currentHour + 1) % 24;
                    // Safety check for infinite loop (shouldn't happen but just in case)
                    if (currentHour === startHour) break;
                }
                return false;
            }

            // For Studying type: 
            // 1. First check if any time in the range is blocked by an Event
            const startTimeStr = (startHour < 10 ? '0' : '') + startHour + ':00';
            const endTimeStr = (endHour < 10 ? '0' : '') + endHour + ':00';

            // Check if start or end time is blocked by Event
            if (blockedStartTimes.includes(startTimeStr) || blockedEndTimes.includes(endTimeStr)) {
                return true;
            }

            // Check if any hour within the range overlaps with Event
            let currentHour = startHour;
            while (currentHour !== endHour) {
                const timeStr = (currentHour < 10 ? '0' : '') + currentHour + ':00';
                if (blockedStartTimes.includes(timeStr)) {
                    return true;
                }
                currentHour = (currentHour + 1) % 24;
                if (currentHour === startHour) break;
            }

            // 2. Then check capacity-based slot availability
            for (const slot of bookedSlots) {
                const bookedStart = parseInt(slot.start_time.split(':')[0]);
                const bookedEnd = parseInt(slot.end_time.split(':')[0]);

                // Check if this is the exact same slot
                if (bookedStart === startHour && bookedEnd === endHour) {
                    return slot.is_full;
                }
            }
            return false;
        }

        // Function to get remaining capacity for a slot
        function getSlotRemainingCapacity(startHour) {
            for (const slot of bookedSlots) {
                const bookedStart = parseInt(slot.start_time.split(':')[0]);
                if (bookedStart === startHour) {
                    return slot.remaining_capacity;
                }
            }
            return slotCapacity; // Full capacity if no bookings
        }

        // Function to mark booked time slots in the UI
        function markBookedSlots() {
            const startTimeSelect = document.getElementById('startTime');
            const endTimeSelect = document.getElementById('endTime');
            const reservationType = document.getElementById('reservationType').value;
            const dateInput = document.getElementById('date');

            if (!startTimeSelect) return;

            // Check if selected date is today to preserve past time disabling
            const selectedDate = new Date(dateInput?.value);
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            selectedDate.setHours(0, 0, 0, 0);
            const isToday = dateInput?.value && selectedDate.getTime() === today.getTime();
            const currentHour = new Date().getHours();

            // Reset styling but preserve disabled state for past times
            Array.from(startTimeSelect.options).forEach(option => {
                if (option.value) {
                    option.classList.remove('booked-slot', 'partial-slot');
                    option.removeAttribute('data-booked');
                    option.removeAttribute('data-partial');

                    // Remove any capacity text but keep the time
                    const originalText = option.textContent.split(' (')[0];
                    option.textContent = originalText;

                    // Check if this is a past time on today's date
                    const optionHour = parseInt(option.value.split(':')[0]);
                    let isPastTime = false;

                    if (isToday) {
                        if (optionHour >= 13 && optionHour <= 23) {
                            isPastTime = currentHour >= optionHour;
                        } else if (optionHour >= 0 && optionHour <= 1) {
                            if (currentHour >= 0 && currentHour <= 1) {
                                isPastTime = currentHour >= optionHour;
                            }
                        }
                    }

                    // Only reset disabled if it's not a past time
                    if (!isPastTime) {
                        option.disabled = false;
                        option.style.color = '';
                    } else {
                        option.disabled = true;
                        option.style.color = '#9ca3af';
                        option.textContent = originalText + ' (Past)';
                    }
                }
            });

            // Also reset end time select
            if (endTimeSelect) {
                Array.from(endTimeSelect.options).forEach(option => {
                    if (option.value) {
                        option.classList.remove('booked-slot');
                        option.removeAttribute('data-booked');
                        const originalText = option.textContent.split(' (')[0];
                        option.textContent = originalText;
                        option.disabled = false;
                        option.style.color = '';
                    }
                });
            }

            // For EVENT type: Block all overlapping times
            if (reservationType === 'Event' && (blockedStartTimes.length > 0 || blockedEndTimes.length > 0)) {
                // Block start times that overlap with existing reservations
                Array.from(startTimeSelect.options).forEach(option => {
                    if (option.value && !option.disabled) {
                        // Check if this time is in the blocked list
                        if (blockedStartTimes.includes(option.value)) {
                            option.classList.add('booked-slot');
                            option.setAttribute('data-booked', 'true');
                            option.disabled = true;
                            option.style.color = '#dc2626';
                            option.textContent = option.textContent.split(' (')[0] + ' (Unavailable)';
                        }
                    }
                });

                // Block end times that overlap with existing reservations
                if (endTimeSelect) {
                    Array.from(endTimeSelect.options).forEach(option => {
                        if (option.value) {
                            if (blockedEndTimes.includes(option.value)) {
                                option.classList.add('booked-slot');
                                option.setAttribute('data-booked', 'true');
                                option.disabled = true;
                                option.style.color = '#dc2626';
                                option.textContent = option.textContent.split(' (')[0] + ' (Unavailable)';
                            }
                        }
                    });
                }
            } else {
                // For STUDYING type: 
                // 1. First block times that overlap with Event reservations
                // 2. Then apply capacity-based logic for Study slots

                // Block start times that overlap with Event reservations
                if (blockedStartTimes.length > 0) {
                    Array.from(startTimeSelect.options).forEach(option => {
                        if (option.value && !option.disabled) {
                            if (blockedStartTimes.includes(option.value)) {
                                option.classList.add('booked-slot');
                                option.setAttribute('data-booked', 'true');
                                option.disabled = true;
                                option.style.color = '#dc2626';
                                option.textContent = option.textContent.split(' (')[0] + ' (Event Reserved)';
                            }
                        }
                    });
                }

                // Block end times that overlap with Event reservations
                if (blockedEndTimes.length > 0 && endTimeSelect) {
                    Array.from(endTimeSelect.options).forEach(option => {
                        if (option.value) {
                            if (blockedEndTimes.includes(option.value)) {
                                option.classList.add('booked-slot');
                                option.setAttribute('data-booked', 'true');
                                option.disabled = true;
                                option.style.color = '#dc2626';
                                option.textContent = option.textContent.split(' (')[0] + ' (Event Reserved)';
                            }
                        }
                    });
                }

                // Now apply capacity-based logic for remaining slots
                Array.from(startTimeSelect.options).forEach(option => {
                    if (option.value && !option.disabled) { // Skip already disabled (past or event-blocked) times
                        const startHour = parseInt(option.value.split(':')[0]);

                        // Find matching slot in booked data
                        for (const slot of bookedSlots) {
                            const bookedStart = parseInt(slot.start_time.split(':')[0]);

                            if (startHour === bookedStart) {
                                if (slot.is_full) {
                                    // Slot is full - disable it
                                    option.classList.add('booked-slot');
                                    option.setAttribute('data-booked', 'true');
                                    option.disabled = true;
                                    option.textContent = option.textContent.split(' (')[0] + ' (FULL - 20/20)';
                                } else if ((slot.current_persons > 0 || slot.current_count > 0)) {
                                    // Slot has some persons but not full - show remaining capacity
                                    const currentPersons = slot.current_persons || slot.current_count || 0;
                                    option.classList.add('partial-slot');
                                    option.setAttribute('data-partial', 'true');
                                    option.textContent = option.textContent.split(' (')[0] + ` (${slot.remaining_capacity} spots left)`;
                                }
                                break;
                            }
                        }
                    }
                });
            }

            // If current selection is now booked (full), clear it
            if (startTimeSelect.value) {
                const selectedOption = startTimeSelect.options[startTimeSelect.selectedIndex];
                if (selectedOption && selectedOption.getAttribute('data-booked') === 'true') {
                    startTimeSelect.value = '';
                    endTimeSelect.value = '';
                    showTimeSlotError('This time slot is full. Please choose another available time.');
                    calculatePrice();
                }
            }

            // Also check end time
            if (endTimeSelect && endTimeSelect.value) {
                const selectedEndOption = endTimeSelect.options[endTimeSelect.selectedIndex];
                if (selectedEndOption && selectedEndOption.getAttribute('data-booked') === 'true') {
                    endTimeSelect.value = '';
                    showTimeSlotError('This end time overlaps with an existing reservation. Please choose another time.');
                    calculatePrice();
                }
            }
        }

        // Function to show error message for booked slots
        function showTimeSlotError(message = 'This time slot is already taken. Please choose another available time.') {
            // Check if error message already exists
            let errorDiv = document.getElementById('timeSlotError');
            if (!errorDiv) {
                errorDiv = document.createElement('div');
                errorDiv.id = 'timeSlotError';
                errorDiv.style.cssText = 'background: #fee2e2; color: #dc2626; padding: 12px 15px; border-radius: 8px; margin: 10px 0; font-size: 14px; border-left: 4px solid #dc2626; display: flex; align-items: center; gap: 10px;';

                const startTimeGroup = document.getElementById('startTime').closest('.form-group');
                startTimeGroup.parentNode.insertBefore(errorDiv, startTimeGroup.nextSibling);
            }
            errorDiv.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i> ' + message;
            errorDiv.style.display = 'flex';

            // Hide after 5 seconds
            setTimeout(() => {
                if (errorDiv) {
                    errorDiv.style.display = 'none';
                }
            }, 5000);
        }

        // Function to validate time slot before form submission
        function validateTimeSlot() {
            const startTime = document.getElementById('startTime').value;
            const endTime = document.getElementById('endTime').value;
            const date = document.getElementById('date').value;
            const reservationType = document.getElementById('reservationType').value;

            if (!startTime || !endTime || !date) return true; // Let other validation handle empty fields

            const startHour = parseInt(startTime.split(':')[0]);
            const endHour = parseInt(endTime.split(':')[0]);

            if (isTimeSlotFull(startHour, endHour)) {
                const message = reservationType === 'Studying' ?
                    'This time slot is full. Please choose another available time.' :
                    'This time slot is already taken. Please choose another available time.';
                showTimeSlotError(message);
                return false;
            }

            return true;
        }

        // Add Event Listeners
        // Ensure all these IDs exist in your HTML
        const inputs = ['reservationType', 'startTime', 'endTime', 'persons'];
        inputs.forEach(id => {
            const element = document.getElementById(id);
            if (element) {
                element.addEventListener('change', calculatePrice);
            }
        });

        // Add specific listener for start time to update end time options
        const startTimeSelect = document.getElementById('startTime');
        if (startTimeSelect) {
            startTimeSelect.addEventListener('change', function() {
                updateEndTimeOptions();
                calculatePrice();
            });
        }

        // Add listener for date change
        const dateInput = document.getElementById('date');
        if (dateInput) {
            dateInput.addEventListener('change', updateAvailableTimes);
            // Run once on page load to set initial state
            if (dateInput.value) {
                updateAvailableTimes();
            }
        }

        // Add listener for reservation type change to re-fetch slot availability
        const reservationTypeSelect = document.getElementById('reservationType');
        if (reservationTypeSelect) {
            reservationTypeSelect.addEventListener('change', function() {
                const dateInput = document.getElementById('date');
                if (dateInput && dateInput.value) {
                    fetchBookedSlots(dateInput.value, this.value);
                }
            });
        }


        // Cart Functions
        function toggleCart() {
            const cartMenu = document.getElementById('cartMenu');
            cartMenu.classList.toggle('active');
        }

        // Clear cart UI after successful checkout
        function clearCartUI() {
            console.log('Clearing cart UI after successful checkout');

            // Hide cart sidebar
            const cartMenu = document.getElementById('cartMenu');
            if (cartMenu) {
                cartMenu.classList.remove('active');
            }

            // Clear cart items container
            const cartItemsContainer = document.querySelector('.cart-items');
            if (cartItemsContainer) {
                cartItemsContainer.innerHTML = '<p class="empty-cart">Your cart is empty</p>';
            }

            // Reset cart count badge
            const cartCountBadge = document.querySelector('.cart-count');
            if (cartCountBadge) {
                cartCountBadge.textContent = '0';
                cartCountBadge.style.display = 'none';
            }

            // Reset cart total displays
            const cartTotal = document.getElementById('cartTotal');
            if (cartTotal) {
                cartTotal.textContent = '0';
            }

            // Update grand total (should now just be reservation fee)
            const grandTotal = document.getElementById('grandTotal');
            const totalAmount = document.getElementById('totalAmount');
            if (grandTotal && totalAmount) {
                grandTotal.textContent = totalAmount.textContent;
            }

            // Hide the order summary section if it exists on the page
            const orderSummarySection = document.querySelector('.order-summary-section');
            if (orderSummarySection) {
                orderSummarySection.style.display = 'none';
            }

            console.log('Cart UI cleared successfully');
        }

        function updateQuantity(index, change) {
            const formData = new FormData();
            formData.append('index', index);
            formData.append('change', change);

            fetch('update-cart.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateCartUI(data);
                    }
                })
                .catch(error => {
                    console.error('Error updating cart:', error);
                });
        }

        // Function to update cart UI dynamically
        function updateCartUI(data) {
            // Update cart count
            const cartCount = document.querySelector('.cart-count');
            const cartBtn = document.querySelector('.cart-btn');

            if (data.cart_count > 0) {
                if (cartCount) {
                    cartCount.textContent = data.cart_count;
                    cartCount.style.display = '';
                } else if (cartBtn) {
                    const badge = document.createElement('span');
                    badge.className = 'cart-count';
                    badge.textContent = data.cart_count;
                    cartBtn.appendChild(badge);
                }
            } else if (cartCount) {
                cartCount.style.display = 'none';
            }

            // Update cart dropdown content
            const cartMenu = document.getElementById('cartMenu');
            if (cartMenu && data.cart_items) {
                if (data.cart_items.length === 0) {
                    cartMenu.innerHTML = `
                        <div class="cart-header">
                            <h3>Shopping Cart</h3>
                        </div>
                        <div class="empty-cart">
                            <div class="empty-cart-icon">🛒</div>
                            <p>Your cart is empty</p>
                        </div>
                    `;
                } else {
                    let itemsHtml = '';
                    data.cart_items.forEach(item => {
                        itemsHtml += `
                            <div class="cart-item">
                                <img src="${escapeHtml(item.image)}" alt="${escapeHtml(item.name)}" class="cart-item-image">
                                <div class="cart-item-details">
                                    <div class="cart-item-name">${escapeHtml(item.name)}</div>
                                    <div class="cart-item-price">₱${numberFormat(item.price)}</div>
                                    <div class="cart-item-quantity">
                                        <button class="qty-btn" onclick="updateQuantity(${item.index}, -1)">-</button>
                                        <span>${item.quantity}</span>
                                        <button class="qty-btn" onclick="updateQuantity(${item.index}, 1)">+</button>
                                    </div>
                                </div>
                            </div>
                        `;
                    });

                    cartMenu.innerHTML = `
                        <div class="cart-header">
                            <h3>Shopping Cart</h3>
                        </div>
                        <div class="cart-items">
                            ${itemsHtml}
                        </div>
                        <div class="cart-footer">
                            <div class="cart-total">
                                <span>Total:</span>
                                <span>₱${numberFormat(data.cart_total)}</span>
                            </div>
                            <div class="cart-action-buttons">
                                <button class="checkout-btn" onclick="continueBooking()">Continue Booking</button>
                                <button class="pickup-later-btn" onclick="pickUpLater()">Pick Up For Later</button>
                            </div>
                        </div>
                    `;
                }
            }

            // Also update cart total on the booking page
            const cartTotal = document.getElementById('cartTotal');
            if (cartTotal) {
                cartTotal.textContent = numberFormat(data.cart_total);
            }

            // Update grand total
            const grandTotal = document.getElementById('grandTotal');
            const totalAmount = document.getElementById('totalAmount');
            if (grandTotal && totalAmount) {
                const reservationFee = parseFloat(totalAmount.textContent.replace(/[^\d]/g, '')) || 0;
                grandTotal.textContent = numberFormat(reservationFee + data.cart_total);
            }
        }

        // Helper function to escape HTML
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text || '';
            return div.innerHTML;
        }

        // Helper function to format numbers
        function numberFormat(num) {
            return Math.round(num).toLocaleString('en-PH');
        }

        function continueBooking() {
            // Already on booking page, just close cart
            toggleCart();
        }

        function pickUpLater() {
            window.location.href = 'cart.php';
        }

        // Close cart when clicking outside
        document.addEventListener('click', function(event) {
            const cartMenu = document.getElementById('cartMenu');
            const cartBtn = document.querySelector('.cart-btn');

            if (!cartBtn.contains(event.target) && !cartMenu.contains(event.target)) {
                cartMenu.classList.remove('active');
            }
        });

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
    </script>
</body>

</html>