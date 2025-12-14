<?php
ob_start();
session_start();
include 'dbcavecafe.php';
ob_end_clean();

header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);

// Check database connection first
if (!$conn) {
    echo json_encode([
        'success' => false,
        'message' => 'Database connection failed. Please check if MySQL is running.'
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (isset($_POST['transaction_reference'])) {
        // Handle transaction reference number submission
        $referenceNum = trim($_POST['transaction_reference']);
        $paymentMethod = $_POST['payment_method'] ?? 'gcash';

        // Validate payment method
        $allowedPaymentMethods = ['gcash', 'maya', 'bank'];
        if (!in_array(strtolower($paymentMethod), $allowedPaymentMethods)) {
            $paymentMethod = 'gcash'; // Default to gcash if invalid
        }

        if (empty($referenceNum)) {
            echo json_encode([
                'success' => false,
                'message' => 'Transaction reference number is required'
            ]);
            exit;
        }

        // Get the reservation_ID from POST or session (e.g., RSV-EV-001 or RSV-ST-001)
        $reservationId = $_POST['reservation_id'] ?? $_SESSION['reservation_id'] ?? null;

        if (empty($reservationId)) {
            echo json_encode([
                'success' => false,
                'message' => 'Reservation ID not found. Please create a new reservation.'
            ]);
            exit;
        }
        
        // Also update session if we got it from POST
        if (!empty($_POST['reservation_id'])) {
            $_SESSION['reservation_id'] = $_POST['reservation_id'];
        }

        // Store reference number as integer (column is now BIGINT(13))
        $referenceNumBigInt = intval($referenceNum);

        // Update reservations table
        $stmt = $conn->prepare("UPDATE reservations SET referenceNUM = ?, payment_method = ? WHERE reservation_ID = ?");

        if (!$stmt) {
            echo json_encode([
                'success' => false,
                'message' => 'Database error: ' . $conn->error
            ]);
            exit;
        }

        $stmt->bind_param('iss', $referenceNumBigInt, $paymentMethod, $reservationId);

        if (!$stmt->execute()) {
            echo json_encode([
                'success' => false,
                'message' => 'Error updating payment: ' . $stmt->error
            ]);
            $stmt->close();
            exit;
        }

        $stmt->close();
        
        // Always fetch and return the reservation data (even if no rows updated, the record exists)
        // Fetch the complete reservation details for receipt
        $receiptStmt = $conn->prepare("SELECT * FROM reservations WHERE reservation_ID = ?");
        $receiptStmt->bind_param('s', $reservationId);
        $receiptStmt->execute();
        $result = $receiptStmt->get_result();
        $reservation = $result->fetch_assoc();
        $receiptStmt->close();

        if ($reservation) {
            // Clear the cart after successful checkout
            unset($_SESSION['cart']);
            unset($_SESSION['booking_cart']);
            unset($_SESSION['order_book_id']);
            
            echo json_encode([
                'success' => true,
                'message' => 'Payment reference saved successfully',
                'reservation_id' => $reservationId,
                'reservation_data' => $reservation,
                'cart_cleared' => true
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Reservation not found with ID: ' . $reservationId
            ]);
        }

        exit;
    }

    // Legacy file upload code (if needed for other purposes)
    if (isset($_FILES['proofOfPayment'])) {
        $targetDir = "uploads/";

        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0777, true);
        }

        $fileName = basename($_FILES['proofOfPayment']['name']);
        $targetFilePath = $targetDir . time() . "_" . $fileName;

        $allowedTypes = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $fileType = strtolower(pathinfo($targetFilePath, PATHINFO_EXTENSION));

        if (!in_array($fileType, $allowedTypes)) {
            echo json_encode([
                'success' => false,
                'message' => 'Invalid file type'
            ]);
            exit;
        }

        if (move_uploaded_file($_FILES['proofOfPayment']['tmp_name'], $targetFilePath)) {
            echo json_encode([
                'success' => true,
                'message' => 'File uploaded successfully'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Error uploading file'
            ]);
        }
        exit;
    }
}

echo json_encode([
    'success' => false,
    'message' => 'Invalid request'
]);
