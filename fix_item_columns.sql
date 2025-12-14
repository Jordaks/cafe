-- Fix item columns in reservations table to store comma-separated values
-- Run this in phpMyAdmin or MySQL command line

-- First, check current column types
-- SHOW COLUMNS FROM reservations;

-- If item_qty and item_price are numeric types, change them to TEXT
ALTER TABLE reservations 
MODIFY COLUMN item_name TEXT,
MODIFY COLUMN item_qty TEXT,
MODIFY COLUMN item_price TEXT;

-- If the columns don't exist, add them:
-- ALTER TABLE reservations ADD COLUMN item_name TEXT AFTER special_request;
-- ALTER TABLE reservations ADD COLUMN item_qty TEXT AFTER item_name;
-- ALTER TABLE reservations ADD COLUMN item_price TEXT AFTER item_qty;
