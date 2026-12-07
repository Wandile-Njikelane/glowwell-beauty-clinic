<?php
// reports.php — admin: completed services report for a date range,
// summarised per service and per therapist, with print and CSV download.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/report-helpers.php';
require_once __DIR__ . '/includes/pagination.php';
require_admin();

$errors = [];

// ---------- Filters (default: this month so far) ----------
$from    = $_GET['from'] ?? date('Y-m-01');
$to      = $_GET['to'] ?? date('Y-m-d');
$staffId = (int)(filter_input(INPUT_GET, 'staff', FILTER_VALIDATE_INT) ?: 0);

$validDate = function (string $d): bool {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
};
if (!$validDate($from) || !$validDate($to)) {
    $errors[] = 'Please enter valid dates. Showing this month instead.';
    $from = date('Y-m-01');
    $to   = date('Y-m-d');
} elseif ($from > $to) {
    $errors[] = 'The "From" date was after the "To" date, so they have been swapped.';
    [$from, $to] = [$to, $from];
}

$staffList = $conn->query("SELECT staff_id, full_name FROM staff ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);

// ---------- Completed appointments in range ----------
// Note: revenue uses each service's current price.
$stmt = $conn->prepare(
    "SELECT a.appointment_id, a.appt_date, a.appt_time,
            u.full_name AS customer, s.name AS service, s.category, s.price,
            st.full_name AS staff
       FROM appointments a
       JOIN users u    ON u.user_id    = a.user_id
       JOIN services s ON s.service_id = a.service_id
       JOIN staff st   ON st.staff_id  = a.staff_id
      WHERE a.status = 'Completed'
        AND a.appt_date BETWEEN ? AND ?
        AND (? = 0 OR a.staff_id = ?)
      ORDER BY a.appt_date DESC, a.appt_time DESC"
);
$stmt->bind_param('ssii', $from, $to, $staffId, $staffId);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// ---------- CSV download ----------
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="glowwell-completed-' . $from . '-to-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Receipt', 'Date', 'Time', 'Customer', 'Service', 'Category', 'Therapist', 'Amount (R)']);
    foreach ($rows as $r) {
        fputcsv($out, [
            'GW-' . str_pad((string)$r['appointment_id'], 5, '0', STR_PAD_LEFT),
            $r['appt_date'], substr($r['appt_time'], 0, 5), $r['customer'],
            $r['service'], $r['category'], $r['staff'], number_format((float)$r['price'], 2, '.', ''),
        ]);
    }
    fclose($out);
    exit;
}

// ---------- Summaries (loops over the rows) ----------
$totalRevenue = 0.0;
$byService = [];
$byStaff   = [];
foreach ($rows as $r) {
    $price = (float)$r['price'];
    $totalRevenue += $price;

    $byService[$r['service']]['count']   = ($byService[$r['service']]['count'] ?? 0) + 1;
    $byService[$r['service']]['revenue'] = ($byService[$r['service']]['revenue'] ?? 0) + $price;

    $byStaff[$r['staff']]['count']   = ($byStaff[$r['staff']]['count'] ?? 0) + 1;
    $byStaff[$r['staff']]['revenue'] = ($byStaff[$r['staff']]['revenue'] ?? 0) + $price;
}
// Highest revenue first
uasort($byService, function ($a, $b) { return $b['revenue'] <=> $a['revenue']; });
uasort($byStaff,   function ($a, $b) { return $b['revenue'] <=> $a['revenue']; });

$visits  = count($rows);
$average = $visits ? $totalRevenue / $visits : 0;

$query = http_build_query(['from' => $from, 'to' => $to, 'staff' => $staffId]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Completed Services Report - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Reports</h1>
    <?php report_tabs('reports.php'); ?>

    <h2>Completed services</h2>
    <p class="muted">
        <?= date('d M Y', strtotime($from)) ?> to <?= date('d M Y', strtotime($to)) ?>
        <?php foreach ($staffList as $s) { if ((int)$s['staff_id'] === $staffId) echo '· ' . e($s['full_name']); } ?>
    </p>

    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <form method="get" class="toolbar no-print">
        <label>From <input type="date" name="from" value="<?= e($from) ?>"></label>
        <label>To <input type="date" name="to" value="<?= e($to) ?>"></label>
        <label>Therapist
            <select name="staff">
                <option value="0">All therapists</option>
                <?php foreach ($staffList as $s): ?>
                    <option value="<?= (int)$s['staff_id'] ?>" <?= (int)$s['staff_id'] === $staffId ? 'selected' : '' ?>><?= e($s['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div>
            <button class="btn">Run report</button>
            <a class="btn secondary" href="reports.php?<?= e($query) ?>&amp;export=csv">Download CSV</a>
            <button type="button" class="btn secondary" onclick="window.print()">Print</button>
        </div>
    </form>

    <div class="kpis">
        <div class="kpi"><span><?= $visits ?></span><label>Completed visits</label></div>
        <div class="kpi"><span>R<?= number_format($totalRevenue, 2) ?></span><label>Revenue</label></div>
        <div class="kpi"><span>R<?= number_format($average, 2) ?></span><label>Average per visit</label></div>
    </div>

    <?php if (!$rows): ?>
        <p class="muted">No completed services in this period. Try a wider date range.</p>
    <?php else: ?>
        <h2>By service</h2>
        <table>
            <thead><tr><th>Service</th><th>Visits</th><th>Revenue</th><th>Share of revenue</th></tr></thead>
            <tbody>
            <?php foreach ($byService as $name => $sum): ?>
                <tr>
                    <td><?= e($name) ?></td>
                    <td><?= $sum['count'] ?></td>
                    <td>R<?= number_format($sum['revenue'], 2) ?></td>
                    <td><?= $totalRevenue > 0 ? round($sum['revenue'] / $totalRevenue * 100) : 0 ?>%</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <h2>By therapist</h2>
        <table>
            <thead><tr><th>Therapist</th><th>Visits</th><th>Revenue</th><th>Share of revenue</th></tr></thead>
            <tbody>
            <?php foreach ($byStaff as $name => $sum): ?>
                <tr>
                    <td><?= e($name) ?></td>
                    <td><?= $sum['count'] ?></td>
                    <td>R<?= number_format($sum['revenue'], 2) ?></td>
                    <td><?= $totalRevenue > 0 ? round($sum['revenue'] / $totalRevenue * 100) : 0 ?>%</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <h2 id="details">All completed services</h2>
        <?php $pg = paginate(count($rows)); // totals above use every row; the list shows 20 per page ?>
        <table>
            <thead><tr><th>Receipt #</th><th>Date</th><th>Customer</th><th>Service</th><th>Therapist</th><th>Amount</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($rows, $pg['offset'], $pg['per_page']) as $r): ?>
                <tr>
                    <td>#GW-<?= str_pad((string)$r['appointment_id'], 5, '0', STR_PAD_LEFT) ?></td>
                    <td><?= date('d M Y', strtotime($r['appt_date'])) ?> <?= substr($r['appt_time'], 0, 5) ?></td>
                    <td><?= e($r['customer']) ?></td>
                    <td><?= e($r['service']) ?></td>
                    <td><?= e($r['staff']) ?></td>
                    <td>R<?= number_format((float)$r['price'], 2) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php pagination_bar($pg, 'details'); ?>
    <?php endif; ?>
</main>
</body>
</html>
