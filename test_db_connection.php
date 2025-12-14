<?php
// test_db_connection.php - quick diagnostics for DB connection

// Include the existing db connection file
require_once 'db_connect.php';

header('Content-Type: text/plain');

try {
    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new Exception('Database connection variable $conn is not set or not a mysqli instance.');
    }

    echo "Connected to MySQL server: " . $conn->host_info . PHP_EOL;
    echo "Client library: " . mysqli_get_client_info() . PHP_EOL;
    echo "Server version: " . $conn->server_info . PHP_EOL;

    // Current DB
    $dbName = $conn->query("SELECT DATABASE() AS db")->fetch_assoc()['db'] ?? '(none)';
    echo "Database selected: " . $dbName . PHP_EOL;

    // Current user
    $currentUser = $conn->query("SELECT CURRENT_USER() AS user")->fetch_assoc()['user'] ?? '(unknown)';
    echo "Current user: " . $currentUser . PHP_EOL;

    // Show tables in the selected DB
    $tables = [];
    $res = $conn->query("SHOW TABLES");
    if ($res) {
        while ($row = $res->fetch_array(MYSQLI_NUM)) {
            $tables[] = $row[0];
        }
    }

    if (count($tables) > 0) {
        echo "Tables found (" . count($tables) . "):\n";
        foreach ($tables as $t) {
            echo " - " . $t . "\n";
        }
    } else {
        echo "No tables found in database (or database not selected).\n";
    }

    // Optional: Try a simple query (if reservations table exists)
    if (in_array('reservations', $tables)) {
        $r = $conn->query('SELECT COUNT(*) AS cnt FROM reservations');
        $count = $r->fetch_assoc()['cnt'] ?? 0;
        echo "Reservations count: " . $count . PHP_EOL;
    }

    echo "\nConnection test completed successfully.\n";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . PHP_EOL;
    exit(1);
}

// Close connection
$conn->close();
