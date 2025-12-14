<?php

$db_servername = "localhost";
$db_username = "root";
$db_password = "";
$db_name = "cavecafe";
$db_socket = "/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock";

try {
    $conn = new mysqli(
        $db_servername,
        $db_username,
        $db_password,
        $db_name,
        3306,
        $db_socket
    );

    // Set charset to utf8mb4
    $conn->set_charset("utf8mb4");

    // Check connection
    if ($conn->connect_error) {
        throw new Exception("Connection failed: " . $conn->connect_error);
    }
} catch (Exception $e) {
    error_log("Database connection error: " . $e->getMessage());
    // For AJAX requests, set error flag instead of dying
    $conn = false;
}
