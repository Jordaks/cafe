<?php
session_start();
include 'db_connect.php'; // Include the connection file

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    // 1. Get data from the form using the 'name' attributes
    $type = $conn->real_escape_string($_POST['reservation_type']);
    $name = $conn->real_escape_string($_POST['full_name']);
    $email = $conn->real_escape_string($_POST['email']);
    $persons = (int)$_POST['person_count'];
    $date = $conn->real_escape_string($_POST['reservation_date']);
    $start = $conn->real_escape_string($_POST['start_time']);
    $end = $conn->real_escape_string($_POST['end_time']);
    $request = $conn->real_escape_string($_POST['special_request']);

    // 2. Prepare SQL Insert Statement
    $sql = "INSERT INTO reservations (reservation_type, full_name, email, person_count, reservation_date, start_time, end_time, special_request) 
            VALUES ('$type', '$name', '$email', '$persons', '$date', '$start', '$end', '$request')";

    // 3. Execute and Check
    if ($conn->query($sql) === TRUE) {
        // Success: Redirect back to booking.php with a success message
        echo "<script>
                alert('Reservation Successful! Thank you, $name.');
                window.location.href='booking.php'; 
              </script>";
    } else {
        // Error
        echo "Error: " . $sql . "<br>" . $conn->error;
    }
}

$conn->close();
