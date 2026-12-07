<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/availability.php';

// Logged-in customers: services they already have an upcoming booking for can't be chosen again
$bookedServices = !empty($_SESSION['user_id']) ? upcoming_booked_services($conn, (int)$_SESSION['user_id']) : [];

if (!function_exists('e')) {
    function e($string) {
        return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>GlowWell Beauty Clinic — Book Online</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include 'includes/header.php'; ?>

<?php // The welcome banner with Create Account / Login is only for visitors who aren't logged in ?>
<?php if (empty($_SESSION['user_id'])): ?>
<section class="hero">
  <h1>GlowWell Beauty Clinic</h1>
  <p>Facials · Massages · Hair · Wellness · Speciality</p>
  <a href="register.php" class="btn">Create Account</a>
  <a href="login.php" class="btn secondary">Login</a>
</section>
<?php endif; ?>

<section class="card" id="booking">
  <h2>Book an Appointment</h2>
  
  <!-- 1. The Form Container -->
  <div id="bookingFormContainer">
      <form id="bookingForm" method="post" action="api/appointments_api.php" novalidate>
        <label>Service
          <select name="service_id" id="service_id" required>
            <option value="">-- choose service --</option>
            <?php
            if (isset($conn) && $conn instanceof mysqli) {
                $r = $conn->query("SELECT service_id, name, price FROM services ORDER BY name");
                if ($r && $r->num_rows > 0) {
                    while ($s = $r->fetch_assoc()) {
                        $booked = $bookedServices[(int)$s['service_id']] ?? null;
                        echo '<option value="' . (int)$s['service_id'] . '" data-price="' . e((string)$s['price']) . '"'
                           . ($booked ? ' disabled' : '') . '>';
                        echo e($s['name']) . ' (R' . number_format((float)$s['price'], 2) . ')';
                        if ($booked) {
                            echo ' — already booked for ' . date('D d M', strtotime($booked['appt_date']));
                        }
                        echo '</option>';
                    }
                }
            }
            ?>
          </select>
        </label>

        <label>Staff
          <select name="staff_id" id="staff_id" required>
            <option value="">-- choose therapist --</option>
            <?php
            if (isset($conn) && $conn instanceof mysqli) {
                $r = $conn->query("SELECT staff_id, full_name FROM staff WHERE is_active=1 ORDER BY full_name");
                if ($r && $r->num_rows > 0) {
                    while ($st = $r->fetch_assoc()) {
                        echo '<option value="' . (int)$st['staff_id'] . '">' . e($st['full_name']) . '</option>';
                    }
                }
            }
            ?>
          </select>
        </label>

        <label>Date
          <input type="date" name="appt_date" id="appt_date" min="<?= date('Y-m-d') ?>" required>
        </label>

        <label>Time
          <input type="time" name="appt_time" id="appt_time" min="08:00" max="17:00" required>
        </label>

        <?php if (!empty($_SESSION['user_id'])): ?>
          <?php // Logged in: the booking uses the account's details, so email and phone aren't asked again ?>
          <label>Your Name
            <input type="text" name="full_name" id="full_name" value="<?= e($_SESSION['full_name'] ?? '') ?>" readonly>
          </label>
          <p class="muted">Booking with the email and phone number on your account. <a href="profile.php">Update them on My Profile.</a></p>
          <?php if ($bookedServices): ?>
            <p class="muted">Services you already have an upcoming booking for are greyed out. To change one, cancel it in <a href="my-bookings.php">My Bookings</a> first.</p>
          <?php endif; ?>
        <?php else: ?>
          <label>Your Name
            <input type="text" name="full_name" id="full_name" required>
          </label>
          <label>Email
            <input type="email" name="email" id="email" required>
          </label>
          <label>Phone
            <input type="tel" name="phone" id="phone" required>
          </label>
        <?php endif; ?>

        <button type="submit" class="btn">Request Booking</button>
        <p id="formMsg" class="msg error" role="status" hidden></p>
      </form>
  </div>

  <!-- 2. The Receipt Container (Hidden by default) -->
  <div id="receiptContainer" class="receipt" hidden>
      <div class="receipt-tick" aria-hidden="true">✔</div>
      <h3>Booking Confirmed!</h3>
      <p>Thank you, <strong id="r_name"></strong>. We have received your booking.</p>

      <div class="receipt-details">
          <p><strong>Service:</strong> <span id="r_service"></span></p>
          <p><strong>Staff:</strong> <span id="r_staff"></span></p>
          <p><strong>Date:</strong> <span id="r_date"></span></p>
          <p><strong>Time:</strong> <span id="r_time"></span></p>
      </div>
      <?php // Shown only when this booking created a new account (see the script below) ?>
      <p class="insight" id="r_account" hidden>
          We've created a GlowWell account for you with this email, and you're now logged in, so you can book again
          or see your bookings. To log in another time, choose a password with
          <a href="forgot-password.php">Forgot your password?</a> using the email and phone number you just entered.
      </p>
      <?php // Reloading the page gives a fresh form, with already-booked services greyed out ?>
      <a href="index.php" class="btn">Book another appointment</a>
      <a href="my-bookings.php" class="btn secondary">View My Bookings</a>
  </div>
</section>

<!-- 3. The JavaScript -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const bookingForm = document.getElementById('bookingForm');
    const formMsg = document.getElementById('formMsg');
    const formContainer = document.getElementById('bookingFormContainer');
    const receiptContainer = document.getElementById('receiptContainer');

    if (bookingForm) {
        bookingForm.addEventListener('submit', function(e) {
            e.preventDefault(); 

            const submitBtn = bookingForm.querySelector('button[type="submit"]');
            submitBtn.textContent = 'Processing...';
            submitBtn.disabled = true;
            formMsg.hidden = true;

            const formData = new FormData(bookingForm);
            
            fetch('<?= BASE_URL ?>api/appointments_api.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.ok) {
                    formContainer.hidden = true;
                    receiptContainer.hidden = false;
                    
                    document.getElementById('r_name').textContent = formData.get('full_name');
                    document.getElementById('r_service').textContent = data.summary.service;
                    document.getElementById('r_staff').textContent = data.summary.staff;
                    
                    const dateObj = new Date(formData.get('appt_date') + 'T00:00:00');
                    const options = { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' };
                    document.getElementById('r_date').textContent = dateObj.toLocaleDateString('en-ZA', options);
                    
                    document.getElementById('r_time').textContent = formData.get('appt_time');
                    document.getElementById('r_account').hidden = !data.account_created;
                } else {
                    // Red message box: the "error" class comes from style.css
                    formMsg.hidden = false;
                    formMsg.textContent = data.message || data.error || 'Please check your details.';
                    submitBtn.textContent = 'Request Booking';
                    submitBtn.disabled = false;
                }
            })
            .catch(error => {
                console.error(error);
                formMsg.hidden = false;
                formMsg.textContent = 'Network error. Please try again.';
                submitBtn.textContent = 'Request Booking';
                submitBtn.disabled = false;
            });
        });
    }
});
</script>
<!-- Therapist filter and free-time buttons for the booking form -->
<script src="<?= BASE_URL ?>assets/js/booking.js"></script>
</body>
</html>