<?php
// report-cancellations.php — admin: cancellation rate and lost revenue,
// per service and per therapist, plus customers who cancel repeatedly.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/report-helpers.php';
require_once __DIR__ . '/includes/pagination.php';
require_admin();

$errors = [];
// Default: the last 90 days plus the next 30 (future bookings can be cancelled too)
[$from, $to] = report_range(date('Y-m-d', strtotime('-90 days')), date('Y-m-d', strtotime('+30 days')), $errors);

$stmt = $conn->prepare(
    "SELECT a.appointment_id, a.appt_date, a.appt_time, a.status,
            u.user_id, u.full_name AS customer, u.email, u.phone,
            s.name AS service, s.price, st.full_name AS staff
       FROM appointments a
       JOIN users u    ON u.user_id    = a.user_id
       JOIN services s ON s.service_id = a.service_id
       JOIN staff st   ON st.staff_id  = a.staff_id
      WHERE a.appt_date BETWEEN ? AND ?
      ORDER BY a.appt_date DESC, a.appt_time DESC"
);
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Adds one booking to a group (per service or per therapist)
function count_booking(array &$group, string $key, bool $isCancelled, float $price): void {
    if (!isset($group[$key])) {
        $group[$key] = ['bookings' => 0, 'cancelled' => 0, 'lost' => 0.0];
    }
    $group[$key]['bookings']++;
    if ($isCancelled) {
        $group[$key]['cancelled']++;
        $group[$key]['lost'] += $price;
    }
}

// Count bookings and cancellations per service, therapist and customer
$total = 0;
$cancelled = 0;
$lost = 0.0;
$byService = [];
$byStaff = [];
$byCustomer = [];
$cancelledRows = [];
foreach ($rows as $r) {
    $isCancelled = $r['status'] === 'Cancelled';
    $price = (float)$r['price'];
    $total++;

    count_booking($byService, $r['service'], $isCancelled, $price);
    count_booking($byStaff, $r['staff'], $isCancelled, $price);

    $uid = (int)$r['user_id'];
    $byCustomer[$uid]['name']      = $r['customer'];
    $byCustomer[$uid]['email']     = $r['email'];
    $byCustomer[$uid]['phone']     = $r['phone'];
    $byCustomer[$uid]['bookings']  = ($byCustomer[$uid]['bookings'] ?? 0) + 1;
    $byCustomer[$uid]['cancelled'] = ($byCustomer[$uid]['cancelled'] ?? 0) + ($isCancelled ? 1 : 0);

    if ($isCancelled) {
        $cancelled++;
        $lost += $price;
        $cancelledRows[] = $r;
    }
}

// Highest cancellation rate first
$byRate = function ($a, $b) {
    return pct($b['cancelled'], $b['bookings']) <=> pct($a['cancelled'], $a['bookings']);
};
uasort($byService, $byRate);
uasort($byStaff, $byRate);

// Customers with 2 or more cancellations in the period
$repeat = array_filter($byCustomer, function ($c) { return $c['cancelled'] >= 2; });
uasort($repeat, function ($a, $b) { return $b['cancelled'] <=> $a['cancelled']; });

$rate = pct($cancelled, $total);
// The list is sorted by rate, so the first service with any cancellations is the worst
$worst = null;
foreach ($byService as $name => $g) {
    if ($g['cancelled'] > 0) {
        $worst = (string)$name;
        break;
    }
}

if (($_GET['export'] ?? '') === 'csv') {
    $out = [];
    foreach ($cancelledRows as $r) {
        $out[] = [$r['appt_date'], substr($r['appt_time'], 0, 5), $r['customer'], $r['email'], $r['phone'],
                  $r['service'], $r['staff'], number_format((float)$r['price'], 2, '.', '')];
    }
    send_csv("glowwell-cancellations-$from-to-$to.csv",
        ['Date', 'Time', 'Customer', 'Email', 'Phone', 'Service', 'Therapist', 'Lost revenue (R)'], $out);
}
$query = http_build_query(['from' => $from, 'to' => $to]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Cancellations Report - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Reports</h1>
    <?php report_tabs('report-cancellations.php'); ?>

    <h2>Cancellations</h2>
    <p class="muted">Appointments dated <?= date('d M Y', strtotime($from)) ?> to <?= date('d M Y', strtotime($to)) ?>. Lost revenue is the price of each cancelled service.</p>

    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <form method="get" class="toolbar no-print">
        <label>From <input type="date" name="from" value="<?= e($from) ?>"></label>
        <label>To <input type="date" name="to" value="<?= e($to) ?>"></label>
        <div>
            <button class="btn">Run report</button>
            <a class="btn secondary" href="?<?= e($query) ?>&amp;export=csv">Download CSV</a>
            <button type="button" class="btn secondary" onclick="window.print()">Print</button>
        </div>
    </form>

    <div class="kpis">
        <div class="kpi"><span><?= $total ?></span><label>Bookings</label></div>
        <div class="kpi"><span><?= $cancelled ?></span><label>Cancelled</label></div>
        <div class="kpi"><span><?= $rate ?>%</span><label>Cancellation rate</label></div>
        <div class="kpi"><span><?= money($lost) ?></span><label>Lost revenue</label></div>
    </div>

    <?php if ($total === 0): ?>
        <p class="muted">No appointments in this period. Try a wider date range.</p>
    <?php else: ?>
        <?php if ($worst !== null): ?>
            <p class="insight">Highest cancellation rate: <strong><?= e($worst) ?></strong>
                (<?= pct($byService[$worst]['cancelled'], $byService[$worst]['bookings']) ?>% of its bookings).
                Consider a reminder message the day before, or a deposit for this service.</p>
        <?php endif; ?>

        <div class="two-col">
            <div>
                <h3>By service</h3>
                <table>
                    <thead><tr><th>Service</th><th>Bookings</th><th>Cancelled</th><th>Rate</th><th>Lost</th></tr></thead>
                    <tbody>
                    <?php foreach ($byService as $name => $g): ?>
                        <tr><td><?= e($name) ?></td><td><?= $g['bookings'] ?></td><td><?= $g['cancelled'] ?></td>
                            <td><?= pct($g['cancelled'], $g['bookings']) ?>%</td><td><?= money($g['lost']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div>
                <h3>By therapist</h3>
                <table>
                    <thead><tr><th>Therapist</th><th>Bookings</th><th>Cancelled</th><th>Rate</th><th>Lost</th></tr></thead>
                    <tbody>
                    <?php foreach ($byStaff as $name => $g): ?>
                        <tr><td><?= e($name) ?></td><td><?= $g['bookings'] ?></td><td><?= $g['cancelled'] ?></td>
                            <td><?= pct($g['cancelled'], $g['bookings']) ?>%</td><td><?= money($g['lost']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <h3>Customers who cancelled 2 or more times</h3>
        <?php if (!$repeat): ?>
            <p class="muted">No repeat cancellations in this period.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Customer</th><th>Email</th><th>Phone</th><th>Bookings</th><th>Cancelled</th></tr></thead>
                <tbody>
                <?php foreach ($repeat as $c): ?>
                    <tr><td><?= e($c['name']) ?></td><td><?= e($c['email']) ?></td><td><?= e($c['phone']) ?></td>
                        <td><?= $c['bookings'] ?></td><td><?= $c['cancelled'] ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h3 id="cancelled-list">Cancelled appointments</h3>
        <?php if (!$cancelledRows): ?>
            <p class="muted">No cancellations in this period.</p>
        <?php else: ?>
            <?php $pg = paginate(count($cancelledRows)); // 20 per page ?>
            <table>
                <thead><tr><th>Date</th><th>Customer</th><th>Service</th><th>Therapist</th><th>Lost</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($cancelledRows, $pg['offset'], $pg['per_page']) as $r): ?>
                    <tr><td><?= date('d M Y', strtotime($r['appt_date'])) ?> <?= substr($r['appt_time'], 0, 5) ?></td>
                        <td><?= e($r['customer']) ?></td><td><?= e($r['service']) ?></td><td><?= e($r['staff']) ?></td>
                        <td><?= money((float)$r['price']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php pagination_bar($pg, 'cancelled-list'); ?>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
