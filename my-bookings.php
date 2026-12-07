<?php
require_once __DIR__ . '/config/db.php';


if (session_status() === PHP_SESSION_NONE) session_start();

// Redirect to login if not logged in
if (empty($_SESSION['user_id'])) {
    header("Location: " . BASE_URL . "login.php");
    exit;
}

require_once __DIR__ . '/includes/pagination.php';

$user_id = (int)$_SESSION['user_id'];

// How many bookings this customer has, for paging (20 per page)
$countStmt = $conn->prepare("SELECT COUNT(*) AS c FROM appointments WHERE user_id = ?");
$countStmt->bind_param("i", $user_id);
$countStmt->execute();
$pg = paginate((int)$countStmt->get_result()->fetch_assoc()['c']);

// Fetch this page of the user's appointments, newest first
$sql = "SELECT a.appointment_id, a.appt_date, a.appt_time, a.status, s.name AS service_name, st.full_name AS staff_name
        FROM appointments a
        JOIN services s ON a.service_id = s.service_id
        JOIN staff st ON a.staff_id = st.staff_id
        WHERE a.user_id = ?
        ORDER BY a.appt_date DESC, a.appt_time DESC
        LIMIT ? OFFSET ?";

$stmt = $conn->prepare($sql);
$stmt->bind_param("iii", $user_id, $pg['per_page'], $pg['offset']);
$stmt->execute();
$result = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>My Bookings - GlowWell</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include 'includes/header.php'; ?>

<section class="card narrow">
  <div class="page-title">
    <h2>My Bookings</h2>
    <?php if ($pg['total'] > 0): ?><a href="index.php#booking" class="btn small">+ Book another appointment</a><?php endif; ?>
  </div>

  <?php // One-time message set by api/cancel_appointment.php ?>
  <?php if (!empty($_SESSION['flash'])): ?>
    <p class="<?= $_SESSION['flash']['type'] === 'success' ? 'success' : 'error' ?>"><?= htmlspecialchars($_SESSION['flash']['text']) ?></p>
    <?php unset($_SESSION['flash']); ?>
  <?php endif; ?>

  <?php if ($pg['total'] === 0): ?>
    <p>You have no appointments booked yet.</p>
    <a href="index.php" class="btn">Book Now</a>
  <?php else: ?>
    <div class="table-scroll">
    <table>
      <thead>
        <tr>
          <th>Service</th>
          <th>Therapist</th>
          <th>Date &amp; Time</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php while ($row = $result->fetch_assoc()): ?>
          <tr>
            <td><?= htmlspecialchars($row['service_name']) ?></td>
            <td><?= htmlspecialchars($row['staff_name']) ?></td>
            <td>
              <?= date('M d, Y', strtotime($row['appt_date'])) ?> at
              <?= date('H:i', strtotime($row['appt_time'])) ?>
            </td>
            <td>
              <?php
                // Only future, still-open bookings can be cancelled by the customer
                $isPast = strtotime($row['appt_date'] . ' ' . $row['appt_time']) <= time();
              ?>
              <?php if ($row['status'] !== 'Cancelled' && $row['status'] !== 'Completed' && !$isPast): ?>
                <!-- We use a simple hidden form for each row -->
                <form action="api/cancel_appointment.php" method="POST" id="form-<?= $row['appointment_id'] ?>" hidden>
                    <input type="hidden" name="appointment_id" value="<?= $row['appointment_id'] ?>">
                </form>
                <!-- Button triggers the modal and passes the ID -->
                <button type="button" class="btn small danger" onclick="openModal(<?= $row['appointment_id'] ?>)">Cancel</button>
              <?php else: ?>
                <span class="status-text"><?= $isPast && in_array($row['status'], ['Pending', 'Confirmed'], true) ? 'Past' : ucfirst($row['status']) ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
    </div>
    <?php pagination_bar($pg); ?>
  <?php endif; ?>
</section>

<!-- Custom Confirmation Modal -->
<div id="cancelModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="cancelTitle">
    <div class="modal-box">
        <h3 id="cancelTitle">Cancel Appointment?</h3>
        <p>Are you sure you want to cancel this appointment?</p>
        <div class="modal-buttons">
            <button type="button" class="btn secondary" onclick="closeModal()">Keep Booking</button>
            <button type="button" class="btn danger" id="confirmBtn" onclick="submitCancel()">Yes, Cancel</button>
        </div>
    </div>
</div>

<script>
    let currentAppointmentId = null;
    const modal = document.getElementById('cancelModal');

    // Open the modal (the "open" class in style.css shows it)
    function openModal(id) {
        currentAppointmentId = id;
        modal.classList.add('open');
    }

    // Close the modal
    function closeModal() {
        currentAppointmentId = null;
        modal.classList.remove('open');
    }

    // Close with the Escape key or by clicking the dark background
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

    // Submit the form
    function submitCancel() {
        if (currentAppointmentId) {
            // Change button text to show it's working
            const btn = document.getElementById('confirmBtn');
            btn.textContent = 'Cancelling...';
            btn.disabled = true;

            // Submit the specific hidden form
            document.getElementById('form-' + currentAppointmentId).submit();
        }
    }
</script>
</body>
</html>
