<?php
// report-peak-times.php — admin: which days and hours are busiest.
// A weekday × hour heatmap of bookings, used to plan shifts and promotions.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/report-helpers.php';
require_admin();

$errors = [];
[$from, $to] = report_range(date('Y-m-d', strtotime('-90 days')), date('Y-m-d', strtotime('+30 days')), $errors);
$staffId = (int)(filter_input(INPUT_GET, 'staff', FILTER_VALIDATE_INT) ?: 0);
$staffList = $conn->query("SELECT staff_id, full_name FROM staff ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);

// Bookings (not cancelled) grouped by weekday and starting hour.
// WEEKDAY(): 0 = Monday ... 6 = Sunday
$stmt = $conn->prepare(
    "SELECT WEEKDAY(a.appt_date) AS wd, HOUR(a.appt_time) AS hr, COUNT(*) AS n, SUM(s.price) AS value
       FROM appointments a
       JOIN services s ON s.service_id = a.service_id
      WHERE a.status <> 'Cancelled'
        AND a.appt_date BETWEEN ? AND ?
        AND (? = 0 OR a.staff_id = ?)
      GROUP BY wd, hr"
);
$stmt->bind_param('ssii', $from, $to, $staffId, $staffId);
$stmt->execute();

$dayNames = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$hoursList = range(8, 16); // clinic opening hours: bookings start 08:00 to 16:xx
$grid = [];                // $grid[weekday][hour] = number of bookings
$dayTotals = array_fill(0, 7, 0);
$hourTotals = array_fill_keys($hoursList, 0);
$dayValue = array_fill(0, 7, 0.0);
$cells = [];               // flat list for "busiest slots"
$total = 0;

foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $wd = (int)$row['wd'];
    $hr = (int)$row['hr'];
    $n  = (int)$row['n'];
    $grid[$wd][$hr] = ($grid[$wd][$hr] ?? 0) + $n;
    $dayTotals[$wd] += $n;
    $dayValue[$wd]  += (float)$row['value'];
    if (isset($hourTotals[$hr])) {
        $hourTotals[$hr] += $n;
    }
    $cells[] = ['wd' => $wd, 'hr' => $hr, 'n' => $n];
    $total += $n;
}

$max = 0;
foreach ($grid as $hoursRow) {
    $max = max($max, ...array_values($hoursRow));
}

// Busiest three slots and the quietest open day (Mon-Sat)
usort($cells, function ($a, $b) { return $b['n'] <=> $a['n']; });
$busiest = array_slice($cells, 0, 3);
$openDays = array_slice($dayTotals, 0, 6, true);
$quietestDay = $total ? array_search(min($openDays), $openDays, true) : null;
$busiestDay  = $total ? array_search(max($dayTotals), $dayTotals, true) : null;

// Background strength for a heatmap cell (0 = empty, 1 = busiest)
function heat(int $n, int $max): string {
    if ($n === 0 || $max === 0) return '';
    $alpha = 0.15 + 0.85 * ($n / $max);
    return 'style="background: rgba(139, 92, 246, ' . round($alpha, 2) . ');' . ($alpha > 0.55 ? ' color: #fff;' : '') . '"';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Peak Times - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Reports</h1>
    <?php report_tabs('report-peak-times.php'); ?>

    <h2>Peak times</h2>
    <p class="muted">Bookings (excluding cancellations) by the day and hour they start, <?= date('d M Y', strtotime($from)) ?> to <?= date('d M Y', strtotime($to)) ?>. Darker = busier.</p>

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
            <button type="button" class="btn secondary" onclick="window.print()">Print</button>
        </div>
    </form>

    <?php if ($total === 0): ?>
        <p class="muted">No bookings in this period. Try a wider date range.</p>
    <?php else: ?>
        <p class="insight">
            Busiest day: <strong><?= $dayNames[$busiestDay] ?></strong> (<?= $dayTotals[$busiestDay] ?> bookings).
            Quietest open day: <strong><?= $dayNames[$quietestDay] ?></strong> (<?= $openDays[$quietestDay] ?>). A good day for promotions or shorter shifts.
            Busiest slots:
            <?= implode(', ', array_map(function ($c) use ($dayNames) {
                return '<strong>' . substr($dayNames[$c['wd']], 0, 3) . ' ' . sprintf('%02d:00', $c['hr']) . '</strong> (' . $c['n'] . ')';
            }, $busiest)) ?>.
        </p>

        <div class="table-scroll">
        <table class="heatmap">
            <thead>
                <tr><th>Day</th>
                    <?php foreach ($hoursList as $h): ?><th><?= sprintf('%02d:00', $h) ?></th><?php endforeach; ?>
                    <th>Total</th><th>Value</th></tr>
            </thead>
            <tbody>
            <?php foreach ($dayNames as $wd => $name): ?>
                <tr>
                    <td><strong><?= $name ?></strong></td>
                    <?php foreach ($hoursList as $h): $n = $grid[$wd][$h] ?? 0; ?>
                        <td <?= heat($n, $max) ?> title="<?= $name ?> <?= sprintf('%02d:00', $h) ?>: <?= $n ?> booking(s)"><?= $n ?: '' ?></td>
                    <?php endforeach; ?>
                    <td><strong><?= $dayTotals[$wd] ?></strong></td>
                    <td><?= money($dayValue[$wd]) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr><th>Total</th>
                    <?php foreach ($hoursList as $h): ?><th><?= $hourTotals[$h] ?></th><?php endforeach; ?>
                    <th><?= $total ?></th><th></th></tr>
            </tfoot>
        </table>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
