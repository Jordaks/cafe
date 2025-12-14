USE cavecafe;

-- Drop the trigger and function
DROP TRIGGER IF EXISTS before_insert_reservation;
DROP FUNCTION IF EXISTS generate_reservation_id;
