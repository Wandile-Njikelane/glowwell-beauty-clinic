<?php
require_once __DIR__ . '/config/db.php';


if (session_status() === PHP_SESSION_NONE) session_start();

// Redirect to login if not logged in
if (empty($_SESSION['user_id'])) {
    header("Location: " . BASE_URL . "login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// 1. Fetch User Details
$userSql = "SELECT full_name, email, phone, created_at FROM users WHERE user_id = ?";
$userStmt = $conn->prepare($userSql);
$userStmt->bind_param("i", $user_id);
$userStmt->execute();
$user = $userStmt->get_result()->fetch_assoc();

// 2. Fetch ALL Appointments (to calculate total spend and separate lists)
 $apptSql = "SELECT a.appointment_id, a.appt_date, a.appt_time, a.status,
            s.name AS service_name, st.full_name AS staff_name 
            FROM appointments a
            JOIN services s ON a.service_id = s.service_id
            JOIN staff st ON a.staff_id = st.staff_id
            WHERE a.user_id = ? 
            ORDER BY a.appt_date DESC, a.appt_time DESC";
$apptStmt = $conn->prepare($apptSql);
$apptStmt->bind_param("i", $user_id);
$apptStmt->execute();
$apptResult = $apptStmt->get_result();

$upcoming_appointments = [];
$history_appointments = [];

while ($row = $apptResult->fetch_assoc()) {
    $isPast = strtotime($row['appt_date'] . ' ' . $row['appt_time']) <= time();
    // Completed, cancelled, or already past (even if not yet closed off by the clinic) goes to history
    if ($row['status'] === 'Completed' || $row['status'] === 'Cancelled' || $isPast) {
        $history_appointments[] = $row;
    }
    // Still to come
    else {
        $upcoming_appointments[] = $row;
    }
}
// Upcoming: soonest first (the query lists newest first, which suits the history)
$upcoming_appointments = array_reverse($upcoming_appointments);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Customer Portal - GlowWell</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include 'includes/header.php'; ?>

<div class="portal-container">
    <!-- Sidebar: Customer Details -->
    <aside class="sidebar">
        <div class="profile-pic">
            <?= strtoupper(substr($user['full_name'] ?? 'C', 0, 1)) ?>
        </div>
        <h3 class="sidebar-name"><?= htmlspecialchars($user['full_name'] ?? 'Customer') ?></h3>

        <hr class="divider">

        <p><strong>Email:</strong><br><?= htmlspecialchars($user['email'] ?? 'N/A') ?></p>
        <p><strong>Phone:</strong><br><?= htmlspecialchars($user['phone'] ?? 'N/A') ?></p>
        <a href="profile.php" class="btn small secondary">Edit profile</a>

        <hr class="divider">
    </aside>

    <!-- Main Content: Appointments -->
    <main class="main-content">
        <div class="page-title">
            <h2>Upcoming Appointments</h2>
            <a href="index.php#booking" class="btn small">+ Book an appointment</a>
        </div>
        <?php if (empty($upcoming_appointments)): ?>
            <p class="muted">You have no upcoming appointments. <a href="index.php#booking">Book one now!</a></p>
        <?php else: ?>
            <?php foreach ($upcoming_appointments as $appt): ?>
                <div class="appt-card">
                    <div class="appt-head">
                        <h4><?= htmlspecialchars($appt['service_name']) ?></h4>
                        <span class="badge <?= strtolower($appt['status']) ?>"><?= htmlspecialchars($appt['status']) ?></span>
                    </div>
                    <p class="appt-meta">
                        <strong>With:</strong> <?= htmlspecialchars($appt['staff_name']) ?><br>
                        <strong>When:</strong> <?= date('l, F j, Y', strtotime($appt['appt_date'])) ?> at <?= date('H:i', strtotime($appt['appt_time'])) ?>
                    </p>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <h2 class="section-gap">Appointment History</h2>
        <?php if (empty($history_appointments)): ?>
            <p class="muted">No past appointments found.</p>
        <?php else: ?>
            <?php foreach ($history_appointments as $appt): ?>
                <div class="appt-card history">
                    <div class="appt-head">
                        <h4><?= htmlspecialchars($appt['service_name']) ?></h4>
                        <span class="badge <?= strtolower($appt['status']) ?>"><?= htmlspecialchars($appt['status']) ?></span>
                    </div>
                    <p class="appt-meta">
                        <strong>With:</strong> <?= htmlspecialchars($appt['staff_name']) ?> |
                        <strong>Date:</strong> <?= date('M j, Y', strtotime($appt['appt_date'])) ?>
                    </p>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>
</div>

</body>
</html>
