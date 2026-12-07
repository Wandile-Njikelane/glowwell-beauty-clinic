<?php
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) session_start();

// Check if user is logged in
if (empty($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: ../my-bookings.php");
    exit;
}

$appointment_id = isset($_POST['appointment_id']) ? (int)$_POST['appointment_id'] : 0;
$user_id = $_SESSION['user_id'];

if ($appointment_id <= 0) {
    $_SESSION['flash'] = ['type' => 'error', 'text' => 'No appointment was selected to cancel.'];
    header("Location: ../my-bookings.php");
    exit;
}

// Verify the appointment belongs to the user and is cancellable
$checkSql = "SELECT status, appt_date, appt_time FROM appointments WHERE appointment_id = ? AND user_id = ?";
$checkStmt = $conn->prepare($checkSql);
$checkStmt->bind_param("ii", $appointment_id, $user_id);
$checkStmt->execute();
$result = $checkStmt->get_result();

if ($result->num_rows === 0) {
    // Either the ID doesn't exist or it belongs to another customer
    $_SESSION['flash'] = ['type' => 'error', 'text' => 'That appointment could not be found.'];
    header("Location: ../my-bookings.php");
    exit;
}

$appointment = $result->fetch_assoc();
// Once the appointment time has passed, only the clinic can close it off (Completed or Cancelled)
$isPast = strtotime($appointment['appt_date'] . ' ' . $appointment['appt_time']) <= time();

// Update the appointment status to cancelled
if ($isPast && $appointment['status'] !== 'Cancelled' && $appointment['status'] !== 'Completed') {
    $_SESSION['flash'] = ['type' => 'error', 'text' => 'This appointment time has already passed, so it can no longer be cancelled online. Please contact the clinic.'];
} elseif ($appointment['status'] !== 'Cancelled' && $appointment['status'] !== 'Completed') {
    $updateSql = "UPDATE appointments SET status = 'Cancelled' WHERE appointment_id = ? AND user_id = ?";
    $updateStmt = $conn->prepare($updateSql);
    $updateStmt->bind_param("ii", $appointment_id, $user_id);
    $updateStmt->execute();
    $_SESSION['flash'] = ['type' => 'success', 'text' => 'Your appointment has been cancelled.'];
} else {
    $_SESSION['flash'] = ['type' => 'error', 'text' => 'This appointment is already ' . strtolower($appointment['status']) . ' and cannot be cancelled.'];
}

// Redirect back to the bookings page (my-bookings.php shows the flash message once)
header("Location: ../my-bookings.php");
exit;
?>