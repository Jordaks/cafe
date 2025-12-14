# Bat Cave Cafe - Database Setup & Connection Guide

## ✅ DATABASE CONNECTION STATUS: CORRECT

Your database connection has been verified and is working properly!

---

## Database Configuration

**Database Name:** `restaurant_db`  
**Host:** localhost (via XAMPP)  
**Username:** root  
**Password:** (empty)  
**MySQL Socket:** `/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock`

---

## Tables Created & Verified

| Table          | Records | Purpose                            |
| -------------- | ------- | ---------------------------------- |
| `reservations` | 2       | Booking/reservation information    |
| `menu_items`   | 6       | Menu items with prices             |
| `bookings`     | 0       | Additional booking details         |
| `orders`       | 0       | Order management                   |
| `order_items`  | 0       | Individual items in orders         |
| `admin_users`  | 1       | Admin credentials (admin/admin123) |
| `settings`     | 9       | Site configuration settings        |

---

## Connection Files Updated

### 1. **db_connect.php** ✓

- Updated with correct XAMPP MySQL socket path
- Uses proper charset (utf8mb4)
- Error handling included

```php
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "restaurant_db";
$socket = "/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock";

$conn = new mysqli("localhost", $username, $password, $dbname, 3306, $socket);
```

### 2. **cavecafe.sql** ✓

- Comprehensive database schema with 7 tables
- Sample data for testing
- Properly formatted for XAMPP import
- All constraints fixed

### 3. **test_connection.php** ✓

- Complete verification tool
- Tests connection and displays database info
- Shows all tables and record counts

---

## How to Use

### Test Connection

```bash
cd /Applications/XAMPP/xamppfiles/htdocs/batcavecafe-main
php test_connection.php
```

### Admin Login

- **URL:** http://localhost/batcavecafe-main/admin-dashboard.php
- **Username:** admin
- **Password:** admin123

### View Bookings

- **URL:** http://localhost/batcavecafe-main/view_bookings.php
- Requires admin login

### Make a Booking

- **URL:** http://localhost/batcavecafe-main/booking.php
- No login required for customers

---

## Key Database Features

### Pricing Model

- **Studying Rate:** ₱50 per person per hour
- **Event Rate:** ₱1,000 per hour

### Booking System

- Automatic reservation ID generation (TMBC-XXXXXXXX-XXX)
- Status tracking: pending, confirmed, pending_payment
- Payment proof storage
- Total amount calculation

### Sample Test Data

1. **Reservation 1:**

   - Name: Juan Dela Cruz
   - Type: Studying
   - Date: 2025-11-25
   - Time: 14:00 - 17:00 (3 hours)
   - Persons: 4
   - Status: confirmed
   - Total: ₱600

2. **Reservation 2:**
   - Name: Maria Santos
   - Type: Event
   - Date: 2025-11-26
   - Time: 18:00 - 22:00 (4 hours)
   - Persons: 15
   - Status: pending
   - Total: ₱4,000

---

## Troubleshooting

### If Connection Still Fails:

1. **Check MySQL is running:**

   ```bash
   ps aux | grep mysql
   ```

2. **Verify database exists:**

   ```bash
   /Applications/XAMPP/xamppfiles/bin/mysql -u root -S /Applications/XAMPP/xamppfiles/var/mysql/mysql.sock -e "SHOW DATABASES;"
   ```

3. **Re-import SQL if needed:**
   ```bash
   /Applications/XAMPP/xamppfiles/bin/mysql -u root -S /Applications/XAMPP/xamppfiles/var/mysql/mysql.sock restaurant_db < cavecafe.sql
   ```

---

## Files Modified

✅ `/db_connect.php` - Database connection with socket  
✅ `/cavecafe.sql` - Complete database schema  
✅ `/test_connection.php` - Connection verification tool

---

## Next Steps

1. **Start Development:**

   - Access http://localhost/batcavecafe-main/

2. **Create More Test Data:**

   - Use the booking form to create new reservations

3. **Update Admin Credentials:**

   - Change default password in production

4. **Configure Settings:**
   - Update rates and operating hours in the `settings` table if needed

---

**Last Updated:** November 21, 2025  
**Status:** ✅ Ready for Development
