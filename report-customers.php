<?php
// report-customers.php — admin: customer insights.
// Top spenders, how many customers come back, and a follow-up list of customers
// who haven't visited for a while and have nothing booked (for calls or promotions).
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/report-helpers.php';
require_once __DIR__ . '/includes/pagination.php';
require_admin();

// "Not seen for" threshold in days, chosen from a fixed list
$allowedDays = [30, 60, 90, 180];
$days = (int)($_GET['days'] ?? 60);
if (!in_array($days, $allowedDays, true)) {
    $days = 60;
}
$cutoff = date('Y-m-d', strtotime("-$days days"));

// Lifetime figures per customer
$customers = $conn->query(
    "SELECT u.user_id, u.full_name, u.email, u.phone, u.created_at, u.is_active,
            COALESCE(SUM(a.status = 'Completed'), 0) AS visits,
            COALESCE(SUM(CASE WHEN a.status = 'Completed' THEN s.price END), 0) AS spend,
            MAX(CASE WHEN a.status = 'Completed' THEN a.appt_date END) AS last_visit,
            MIN(CASE WHEN a.status IN ('Pending', 'Confirmed') AND a.appt_date >= CURDATE() THEN a.appt_date END) AS next_booking,
            COALESCE(SUM(a.status = 'Cancelled'), 0) AS cancelled
       FROM users u
       LEFT JOIN appointments a ON a.user_id = u.user_id
       LEFT JOIN services s     ON s.service_id = a.service_id
      WHERE u.role = 'customer'
      GROUP BY u.user_id, u.full_name, u.email, u.phone, u.created_at, u.is_active
      ORDER BY spend DESC, visits DESC"
)->fetch_all(MYSQLI_ASSOC);

// Each customer's most-booked completed service (useful for a personal offer)
$favourite = [];
$fav = $conn->query(
    "SELECT a.user_id, s.name, COUNT(*) AS n
       FROM appointments a
       JOIN services s ON s.service_id = a.service_id
      WHERE a.status = 'Completed'
      GROUP BY a.user_id, s.service_id, s.name
      ORDER BY a.user_id, n DESC, s.name"
);
foreach ($fav as $row) {
    if (!isset($favourite[(int)$row['user_id']])) {
        $favourite[(int)$row['user_id']] = $row['name']; // first row per customer = most booked
    }
}

// KPIs and the follow-up list
$total = count($customers);
$withVisit = 0;
$returning = 0;
$spendSum = 0.0;
$newThisMonth = 0;
$followUp = [];
foreach ($customers as $c) {
    $visits = (int)$c['visits'];
    if ($visits >= 1) {
        $withVisit++;
        $spendSum += (float)$c['spend'];
    }
    if ($visits >= 2) {
        $returning++;
    }
    if ($c['created_at'] !== null && $c['created_at'] >= date('Y-m-01')) {
        $newThisMonth++;
    }
    // Nothing booked, and either never visited or not since the cutoff
    // Deactivated accounts are never followed up
    if ((int)$c['is_active'] === 1 && $c['next_booking'] === null && ($c['last_visit'] === null || $c['last_visit'] < $cutoff)) {
        $followUp[] = $c;
    }
}
$avgSpend = $withVisit ? $spendSum / $withVisit : 0;
$top = array_slice(array_filter($customers, function ($c) { return (int)$c['visits'] > 0; }), 0, 10);

if (($_GET['export'] ?? '') === 'csv') {
    $out = [];
    foreach ($followUp as $c) {
        $out[] = [$c['full_name'], $c['email'], $c['phone'], (int)$c['visits'],
                  number_format((float)$c['spend'], 2, '.', ''), $c['last_visit'] ?? 'Never',
                  $favourite[(int)$c['user_id']] ?? ''];
    }
    send_csv("glowwell-follow-up-$days-days.csv",
        ['Customer', 'Email', 'Phone', 'Completed visits', 'Total spend (R)', 'Last visit', 'Favourite service'], $out);
}

// "12 days ago" style text
function days_ago(?string $date): string {
    if ($date === null) return 'Never';
    $n = (int)floor((strtotime(date('Y-m-d')) - strtotime($date)) / 86400);
    return date('d M Y', strtotime($date)) . ' (' . ($n === 0 ? 'today' : "$n days ago") . ')';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Customer Insights - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Reports</h1>
    <?php report_tabs('report-customers.php'); ?>

    <h2>Customer insights</h2>
    <p class="muted">All-time figures for registered customers. Spend counts completed visits only.</p>

    <div class="kpis">
        <div class="kpi"><span><?= $total ?></span><label>Customers</label></div>
        <div class="kpi"><span><?= $newThisMonth ?></span><label>New this month</label></div>
        <div class="kpi"><span><?= pct($returning, $withVisit) ?>%</span><label>Came back (2+ visits)</label></div>
        <div class="kpi"><span><?= money($avgSpend) ?></span><label>Average spend per customer</label></div>
    </div>

    <h3>Top customers by spend</h3>
    <?php if (!$top): ?>
        <p class="muted">No completed visits yet.</p>
    <?php else: ?>
        <table>
            <thead><tr><th>#</th><th>Customer</th><th>Visits</th><th>Total spend</th><th>Favourite service</th><th>Last visit</th><th>Next booking</th></tr></thead>
            <tbody>
            <?php $rank = 1; foreach ($top as $c): ?>
                <tr>
                    <td><?= $rank++ ?></td>
                    <td><strong><?= e($c['full_name']) ?></strong><br><small class="muted"><?= e($c['email']) ?></small></td>
                    <td><?= (int)$c['visits'] ?></td>
                    <td><?= money((float)$c['spend']) ?></td>
                    <td><?= e($favourite[(int)$c['user_id']] ?? '—') ?></td>
                    <td><?= $c['last_visit'] ? date('d M Y', strtotime($c['last_visit'])) : '—' ?></td>
                    <td><?= $c['next_booking'] ? date('d M Y', strtotime($c['next_booking'])) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h3 id="follow-up">Follow-up list</h3>
    <form method="get" class="toolbar no-print">
        <label>Not seen for at least
            <select name="days">
                <?php foreach ($allowedDays as $d): ?>
                    <option value="<?= $d ?>" <?= $d === $days ? 'selected' : '' ?>><?= $d ?> days</option>
                <?php endforeach; ?>
            </select>
        </label>
        <div>
            <button class="btn">Update list</button>
            <a class="btn secondary" href="?days=<?= $days ?>&amp;export=csv">Download CSV</a>
            <button type="button" class="btn secondary" onclick="window.print()">Print</button>
        </div>
    </form>
    <p class="muted">Customers with nothing booked who either never completed a visit or haven't been in for <?= $days ?>+ days. Good candidates for a call or a personal offer on their favourite service.</p>

    <?php if (!$followUp): ?>
        <p class="success">Everyone is either booked in or visited recently.</p>
    <?php else: ?>
        <?php $pg = paginate(count($followUp)); // 20 per page; the CSV still has everyone ?>
        <table>
            <thead><tr><th>Customer</th><th>Phone</th><th>Visits</th><th>Last visit</th><th>Favourite service</th><th>Cancelled</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($followUp, $pg['offset'], $pg['per_page']) as $c): ?>
                <tr>
                    <td><strong><?= e($c['full_name']) ?></strong><br><small class="muted"><?= e($c['email']) ?></small></td>
                    <td><?= e($c['phone']) ?></td>
                    <td><?= (int)$c['visits'] ?></td>
                    <td><?= days_ago($c['last_visit']) ?></td>
                    <td><?= e($favourite[(int)$c['user_id']] ?? '—') ?></td>
                    <td><?= (int)$c['cancelled'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php pagination_bar($pg, 'follow-up'); ?>
    <?php endif; ?>
</main>
</body>
</html>
