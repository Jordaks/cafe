CREATE DATABASE IF NOT EXISTS cavecafe;
USE cavecafe;

-- Main table
CREATE TABLE IF NOT EXISTS reservations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    reservation_ID VARCHAR(50) UNIQUE NOT NULL,
    reservation_type VARCHAR(50) NOT NULL,
    full_name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    person_count INT NOT NULL,
    reservation_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    special_request TEXT,
    total_amount DECIMAL(10,2) NOT NULL,
    payment_method VARCHAR(50),
    referenceNUM INT(15),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE orders (
    id INT(11) AUTO_INCREMENT PRIMARY KEY,
    cart_items TEXT NOT NULL,
    payment_method ENUM('gcash', 'maya', 'bank transfer') NOT NULL,
    full_name VARCHAR(255) NOT NULL,
    reference_number VARCHAR(100) NOT NULL,
    pickup_date DATE NOT NULL,
    pickup_time TIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

