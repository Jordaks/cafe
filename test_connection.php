<?php
// Database Connection Test

echo "===== DATABASE CONNECTION TEST =====\n";
echo "Testing connection to restaurant_db...\n\n";

// Connection Details
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "restaurant_db";
$socket = "/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock"; // XAMPP MySQL socket

// Create connection with socket
$conn = new mysqli("localhost", $username, $password, $dbname, 3306, $socket);

// Check connection
if ($conn->connect_error) {
    echo "❌ CONNECTION FAILED!\n";
    echo "Error: " . $conn->connect_error . "\n";
    echo "\nTroubleshooting:\n";
    echo "1. Make sure XAMPP MySQL service is running\n";
    echo "2. Make sure database 'restaurant_db' exists\n";
    echo "3. Import cavecafe.sql into the database\n";
    die();
}

echo "✅ CONNECTION SUCCESSFUL!\n";
echo "Connected to: " . $conn->server_info . "\n";
echo "Database: " . $dbname . "\n\n";

// Get database info
echo "===== DATABASE INFORMATION =====\n";

$result = $conn->query("SELECT DATABASE() as db_name");
if ($result) {
    $row = $result->fetch_assoc();
    echo "Active Database: " . $row['db_name'] . "\n";
}

echo "\n===== TABLES IN DATABASE =====\n";

$result = $conn->query("SHOW TABLES");
if ($result) {
    $tables = [];
    while ($row = $result->fetch_row()) {
        $tables[] = $row[0];
    }

    if (empty($tables)) {
        echo "⚠️  No tables found. Import cavecafe.sql first.\n";
    } else {
        echo "Found " . count($tables) . " table(s):\n";
        foreach ($tables as $table) {
            echo "  ✓ " . $table . "\n";
        }
    }
} else {
    echo "❌ Error: " . $conn->error . "\n";
}

echo "\n===== TABLE RECORD COUNTS =====\n";

$tables = ['reservations', 'menu_items', 'bookings', 'orders', 'order_items', 'admin_users', 'settings'];

foreach ($tables as $table) {
    $result = $conn->query("SELECT COUNT(*) as count FROM " . $table);
    if ($result) {
        $row = $result->fetch_assoc();
        echo $table . ": " . $row['count'] . " records\n";
    } else {
        echo $table . ": Table not found or error\n";
    }
}

echo "\n===== SAMPLE DATA =====\n";

// Check reservations
$result = $conn->query("SELECT reservation_id, full_name, status FROM reservations LIMIT 2");
if ($result && $result->num_rows > 0) {
    echo "\nReservations:\n";
    while ($row = $result->fetch_assoc()) {
        echo "  - " . $row['reservation_id'] . " | " . $row['full_name'] . " | Status: " . $row['status'] . "\n";
    }
} else {
    echo "No reservations found\n";
}

// Check admin users
$result = $conn->query("SELECT username FROM admin_users LIMIT 1");
if ($result && $result->num_rows > 0) {
    echo "\nAdmin Users:\n";
    while ($row = $result->fetch_assoc()) {
        echo "  - " . $row['username'] . "\n";
    }
}

echo "\n✅ ALL TESTS COMPLETED!\n";
echo "\nNext Steps:\n";
echo "1. If all tables exist with data, your connection is CORRECT\n";
echo "2. Open http://localhost/batcavecafe-main/coffee-landing.php in your browser\n";
echo "3. Login with: username=admin, password=admin123\n";

$conn->close();
