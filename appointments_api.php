<?php
// This file answers in JSON. Printed PHP warnings would break the JSON (the browser would
// only show "Network error"), so errors are written to the PHP error log instead.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Anything unexpected still gets a proper JSON reply instead of a broken page
set_exception_handler(function (Throwable $e): void {
    error_log('Booking API error: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => false, 'message' => 'Sorry, something went wrong on our side. Please try again.']);
});

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/availability.php';
require_once __DIR__ . '/../includes/mailer.php';   // app_url() for the "choose a password" link

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

function respond(bool $ok, string $message, array $extra = []): void {
    echo json_encode(array_merge(['ok' => $ok, 'message' => $message], $extra));
    exit;
}

$serviceId = filter_input(INPUT_POST, 'service_id', FILTER_VALIDATE_INT);
$staffId   = filter_input(INPUT_POST, 'staff_id',   FILTER_VALIDATE_INT);
$date      = trim($_POST['appt_date'] ?? '');
$time      = trim($_POST['appt_time'] ?? '');
$fullName  = trim($_POST['full_name'] ?? '');
$email     = trim($_POST['email'] ?? '');
$phone     = trim($_POST['phone'] ?? '');

// Logged-in customers book with their account details (the form doesn't ask for email/phone)
if (!empty($_SESSION['user_id'])) {
    $acc = $conn->prepare("SELECT full_name, email, phone FROM users WHERE user_id = ?");
    $sessionUserId = (int)$_SESSION['user_id'];
    $acc->bind_param('i', $sessionUserId);
    $acc->execute();
    $account = $acc->get_result()->fetch_assoc();
    if (!$account) {
        respond(false, 'Your session has expired. Please log in again.');
    }
    $fullName = $account['full_name'];
    $email    = $account['email'];
    $phone    = $account['phone'];
}

$errors = [];

if (empty($serviceId) || !is_numeric($serviceId)) {
    $errors[] = 'Please choose a service.';
}
if (empty($staffId) || !is_numeric($staffId)) {
    $errors[] = 'Please choose a staff member.';
}
if (empty($date)) {
    $errors[] = 'Please choose a date.';
} elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $errors[] = 'Date format is invalid (expected YYYY-MM-DD).';
} else {
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    if (!checkdate($m, $d, $y)) {
        $errors[] = 'That date does not exist.';
    } elseif ($date < date('Y-m-d')) {
        $errors[] = 'Please choose today or a future date.';
    }
}
if (empty($time)) {
    $errors[] = 'Please choose a time.';
} elseif (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time)) {
    $errors[] = 'Time format is invalid (expected HH:MM).';
} elseif ($time < '08:00' || $time > '17:00') {
    $errors[] = 'Bookings are only available between 08:00 and 17:00.';
}
if (empty($fullName)) {
    $errors[] = 'Your full name is required.';
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'A valid email address is required.';
}
if (empty($phone) || !preg_match('/^[0-9+\s-]{7,20}$/', $phone)) {
    $errors[] = 'A valid phone number is required.';
}

if (!empty($errors)) {
    respond(false, implode(' ', $errors));
}

// Therapist offers the service, is on shift, and is free for the whole treatment.
// Checked before the account lookup so no account is created for an unavailable slot.
$problem = check_availability($conn, (int)$staffId, (int)$serviceId, $date, $time);
if ($problem !== null) {
    respond(false, $problem);
}

$userId = null;
$accountCreated = false;

if (!empty($_SESSION['user_id'])) {
    // Logged-in customer → use their ID
    $userId = (int)$_SESSION['user_id'];

    // Only one upcoming booking per service (cancelled and past bookings don't count)
    if ($problem = duplicate_service_problem($conn, $userId, (int)$serviceId)) {
        respond(false, $problem);
    }
} else {
    // Logged-out booking: only allowed for a NEW email (creates the account).
    // An existing account must log in first, so nobody can book in someone else's name.
    $lookup = $conn->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
    $lookup->bind_param('s', $email);
    $lookup->execute();
    $found = $lookup->get_result()->fetch_assoc();

    if ($found) {
        respond(false, 'This email already has a GlowWell account. Please log in to book. '
                     . 'If you have never set a password, use "Forgot your password?" on the login page.');
    } else {
        // Generate a random temporary password; customer can reset later
        $tempHash = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        $insUser  = $conn->prepare(
            "INSERT INTO users (full_name, email, phone, password_hash, role)
             VALUES (?, ?, ?, ?, 'customer')"
        );
        $insUser->bind_param('ssss', $fullName, $email, $phone, $tempHash);
        try {
            $insUser->execute();
            $userId = (int)$conn->insert_id;

            // The account didn't exist a moment ago, so it is safe to log this visitor in to it.
            // They can then book again straight away and see My Bookings.
            session_regenerate_id(true);
            $_SESSION['user_id']   = $userId;
            $_SESSION['full_name'] = $fullName;
            $_SESSION['role']      = 'customer';
            $accountCreated = true;
        } catch (mysqli_sql_exception $e) {
            error_log('User create failed: ' . $e->getMessage());
            respond(false, 'We could not create your account. Please try logging in.');
        }
    }
}


$ins = $conn->prepare(
    "INSERT INTO appointments (user_id, service_id, staff_id, appt_date, appt_time, status)
     VALUES (?, ?, ?, ?, ?, 'Confirmed')"
);
$ins->bind_param('iiiss', $userId, $serviceId, $staffId, $date, $time);

try {
    $ins->execute();
    $appointmentId = (int)$conn->insert_id;

    // Fetch summary for the response payload
    $sum = $conn->prepare(
        "SELECT s.name AS service, st.full_name AS staff, a.appt_date, a.appt_time, a.status
         FROM appointments a
         JOIN services s ON s.service_id = a.service_id
         JOIN staff st   ON st.staff_id  = a.staff_id
         WHERE a.appointment_id = ?"
    );
    $sum->bind_param('i', $appointmentId);
    $sum->execute();
    $summary = $sum->get_result()->fetch_assoc();

    // --- NATIVE PHP EMAIL NOTIFICATION ---
    try {
        $to = $email;
        $subject = "Booking Confirmed - GlowWell Beauty Clinic";
        $message = "Hi $fullName,\n\n";
        $message .= "Your appointment has been successfully booked!\n\n";
        $message .= "Service: " . ($summary['service'] ?? 'Service') . "\n";
        $message .= "Staff: " . ($summary['staff'] ?? 'Staff') . "\n";
        $message .= "Date: " . $date . "\n";
        $message .= "Time: " . $time . "\n\n";
        if ($accountCreated) {
            $message .= "We've created a GlowWell account for you with this email address.\n";
            $message .= "To log in next time, choose a password at " . app_url('forgot-password.php')
                      . " using this email address and the phone number you booked with.\n\n";
        }
        $message .= "Thank you for choosing GlowWell!";
        
        $headers = "From: no-reply@glowwell.co.za\r\n";
        $headers .= "Reply-To: support@glowwell.co.za\r\n";

        // Send email (suppress warnings)
        @mail($to, $subject, $message, $headers);
        
        // Save a copy for testing
        @file_put_contents(__DIR__ . '/last_email_sent.txt', "TO: $to\nSUBJECT: $subject\n\n$message");
    } catch (Throwable $e) {
        // If email fails, do nothing. The booking should still succeed.
    }
    respond(true, 'Booking confirmed!', [
        'appointment_id'  => $appointmentId,
        'summary'         => $summary,
        'account_created' => $accountCreated,   // the page explains the new account
    ]);

} catch (mysqli_sql_exception $e) {
    // UNIQUE constraint uq_active_slot → someone took this exact slot a moment ago
    if ($e->getCode() === 1062) {
        respond(false, 'That time slot is already booked. Please choose another time.');
    }
    error_log('Booking insert failed: ' . $e->getMessage());
    respond(false, 'Sorry, we could not save your booking. Please try again.');
}