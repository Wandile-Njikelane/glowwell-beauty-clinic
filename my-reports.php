<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php'; 
require_login(); // Only logged-in users can see this
require_once __DIR__ . '/includes/pagination.php';

$user_id = $_SESSION['user_id'];

// Fetch User Details
$userStmt = $conn->prepare("SELECT full_name, email FROM users WHERE user_id = ?");
$userStmt->bind_param("i", $user_id);
$userStmt->execute();
$user = $userStmt->get_result()->fetch_assoc();

// Fetch ONLY Completed appointments for reporting
$sql = "SELECT a.appointment_id, a.appt_date, a.appt_time, a.status, 
               s.name AS service_name, s.price AS service_price, 
               st.full_name AS staff_name 
        FROM appointments a
        JOIN services s ON a.service_id = s.service_id
        JOIN staff st ON a.staff_id = st.staff_id
        WHERE a.user_id = ? AND a.status = 'Completed'
        ORDER BY a.appt_date DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

$total_visits = 0;
$total_spent = 0;
$completed_appointments = [];

while ($row = $result->fetch_assoc()) {
    $completed_appointments[] = $row;
    $total_visits++;
    $total_spent += (float)$row['service_price'];
}

// Totals above use every visit; the receipt list shows 20 per page
$pg = paginate(count($completed_appointments));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>My Reports - GlowWell</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include 'includes/header.php'; ?>

<main class="container">
    <h2>Client Activity Report</h2>
    <p class="muted">Showing completed visits for <strong><?= e($user['full_name']) ?></strong> (<?= e($user['email']) ?>)</p>

    <div class="kpis">
        <div class="kpi"><span><?= $total_visits ?></span><label>Total Completed Visits</label></div>
        <div class="kpi"><span>R<?= number_format($total_spent, 2) ?></span><label>Total Spend</label></div>
    </div>

    <h3>Receipt History</h3>

    <?php if (count($completed_appointments) === 0): ?>
        <p class="status-text">You have not completed any appointments yet.</p>
    <?php else: ?>
        <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th>Receipt #</th>
                    <th>Date</th>
                    <th>Service Provided</th>
                    <th>Therapist</th>
                    <th>Amount Paid</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_slice($completed_appointments, $pg['offset'], $pg['per_page']) as $appt): ?>
                    <tr>
                        <td>#GW-<?= str_pad((string)$appt['appointment_id'], 5, '0', STR_PAD_LEFT) ?></td>
                        <td><?= date('M d, Y', strtotime($appt['appt_date'])) ?></td>
                        <td><?= e($appt['service_name']) ?></td>
                        <td><?= e($appt['staff_name']) ?></td>
                        <td><strong>R<?= number_format((float)$appt['service_price'], 2) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php pagination_bar($pg); ?>
    <?php endif; ?>
</main>

</body>
</html>
