<?php
// report-utilisation.php — admin: how much of each therapist's rostered time is booked.
// Helps decide where to add or cut shifts. Bookings outside any shift are flagged.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/availability.php';
require_once __DIR__ . '/includes/report-helpers.php';
require_admin();

$errors = [];
// Default: this week and next (Monday to Sunday)
$monday = date('Y-m-d', strtotime('monday this week'));
[$from, $to] = report_range($monday, date('Y-m-d', strtotime($monday . ' +13 days')), $errors);

// One row per therapist, filled in by the loops below
$staff = [];
foreach ($conn->query("SELECT staff_id, full_name FROM staff WHERE is_active = 1 ORDER BY full_name") as $s) {
    $staff[(int)$s['staff_id']] = [
        'name' => $s['full_name'], 'rostered' => 0, 'booked' => 0, 'outside' => 0,
        'bookings' => 0, 'completed' => 0, 'revenue' => 0.0, 'cancelled' => 0,
    ];
}

// Rostered minutes, and each shift kept per therapist and day for the "outside shifts" check
$shiftsByDay = [];
$stmt = $conn->prepare("SELECT staff_id, work_date, start_time, end_time FROM schedules WHERE work_date BETWEEN ? AND ?");
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $sh) {
    $id = (int)$sh['staff_id'];
    if (!isset($staff[$id])) continue;
    $start = time_to_min($sh['start_time']);
    $end   = time_to_min($sh['end_time']);
    $staff[$id]['rostered'] += $end - $start;
    $shiftsByDay[$id][$sh['work_date']][] = [$start, $end];
}

// Bookings in the period
$stmt = $conn->prepare(
    "SELECT a.staff_id, a.appt_date, a.appt_time, a.status, s.duration_min, s.price
       FROM appointments a
       JOIN services s ON s.service_id = a.service_id
      WHERE a.appt_date BETWEEN ? AND ?"
);
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $a) {
    $id = (int)$a['staff_id'];
    if (!isset($staff[$id])) continue;

    if ($a['status'] === 'Cancelled') {
        $staff[$id]['cancelled']++;
        continue;
    }
    $staff[$id]['bookings']++;
    if ($a['status'] === 'Completed') {
        $staff[$id]['completed']++;
        $staff[$id]['revenue'] += (float)$a['price'];
    }

    // Does the booking fit inside one of that day's shifts?
    $start  = time_to_min($a['appt_time']);
    $end    = $start + (int)$a['duration_min'];
    $inside = false;
    foreach ($shiftsByDay[$id][$a['appt_date']] ?? [] as [$sStart, $sEnd]) {
        if ($start >= $sStart && $end <= $sEnd) { $inside = true; break; }
    }
    if ($inside) {
        $staff[$id]['booked'] += $end - $start;
    } else {
        $staff[$id]['outside'] += $end - $start;
    }
}

// Totals and a plain-English note per therapist
$tot = ['rostered' => 0, 'booked' => 0, 'outside' => 0, 'bookings' => 0, 'completed' => 0, 'revenue' => 0.0, 'cancelled' => 0];
foreach ($staff as &$row) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $row[$k];
    }
    $row['util'] = pct($row['booked'], $row['rostered']);
    if ($row['rostered'] === 0) {
        $row['note'] = $row['bookings'] ? 'Has bookings but no shifts. Add shifts on the Schedules page.' : 'Not rostered in this period.';
    } elseif ($row['util'] >= 85) {
        $row['note'] = 'Nearly fully booked. Consider extra shifts.';
    } elseif ($row['util'] < 30) {
        $row['note'] = 'Lots of free time. Consider promotions or fewer shifts.';
    } else {
        $row['note'] = 'Healthy level of bookings.';
    }
}
unset($row);
$totalUtil = pct($tot['booked'], $tot['rostered']);

if (($_GET['export'] ?? '') === 'csv') {
    $rows = [];
    foreach ($staff as $r) {
        $rows[] = [$r['name'], round($r['rostered'] / 60, 1), round($r['booked'] / 60, 1), $r['util'],
                   $r['bookings'], $r['completed'], number_format($r['revenue'], 2, '.', ''), $r['cancelled'],
                   round($r['outside'] / 60, 1)];
    }
    send_csv("glowwell-utilisation-$from-to-$to.csv",
        ['Therapist', 'Rostered hours', 'Booked hours', 'Utilisation %', 'Bookings', 'Completed', 'Revenue (R)', 'Cancelled', 'Hours booked outside shifts'],
        $rows);
}
$query = http_build_query(['from' => $from, 'to' => $to]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Staff Utilisation - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Reports</h1>
    <?php report_tabs('report-utilisation.php'); ?>

    <h2>Staff utilisation</h2>
    <p class="muted"><?= date('d M Y', strtotime($from)) ?> to <?= date('d M Y', strtotime($to)) ?>. Utilisation = booked hours inside shifts ÷ rostered hours. Cancelled bookings are not counted as booked time.</p>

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
        <div class="kpi"><span><?= $totalUtil ?>%</span><label>Overall utilisation</label></div>
        <div class="kpi"><span><?= hours($tot['rostered']) ?></span><label>Rostered</label></div>
        <div class="kpi"><span><?= hours($tot['booked']) ?></span><label>Booked</label></div>
        <div class="kpi"><span><?= hours(max(0, $tot['rostered'] - $tot['booked'])) ?></span><label>Free to sell</label></div>
    </div>

    <?php if ($tot['outside'] > 0): ?>
        <p class="error"><?= hours($tot['outside']) ?> of bookings fall outside any shift. Those therapists were booked while not rostered. Add shifts for those days or reschedule the bookings.</p>
    <?php endif; ?>

    <div class="table-scroll">
    <table>
        <thead>
            <tr><th>Therapist</th><th>Rostered</th><th>Booked</th><th>Utilisation</th><th>Bookings</th><th>Completed</th><th>Revenue</th><th>Cancelled</th><th>Note</th></tr>
        </thead>
        <tbody>
        <?php foreach ($staff as $r): ?>
            <tr>
                <td><strong><?= e($r['name']) ?></strong></td>
                <td><?= hours($r['rostered']) ?></td>
                <td><?= hours($r['booked']) ?><?php if ($r['outside']): ?><br><small class="muted">+<?= hours($r['outside']) ?> outside shifts</small><?php endif; ?></td>
                <td>
                    <?php if ($r['rostered'] > 0): ?>
                        <div class="meter" title="<?= $r['util'] ?>%"><span style="width: <?= min(100, $r['util']) ?>%"></span></div>
                        <?= $r['util'] ?>%
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td><?= $r['bookings'] ?></td>
                <td><?= $r['completed'] ?></td>
                <td><?= money($r['revenue']) ?></td>
                <td><?= $r['cancelled'] ?></td>
                <td><small><?= e($r['note']) ?></small></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <th>Total</th><th><?= hours($tot['rostered']) ?></th><th><?= hours($tot['booked']) ?></th><th><?= $totalUtil ?>%</th>
                <th><?= $tot['bookings'] ?></th><th><?= $tot['completed'] ?></th><th><?= money($tot['revenue']) ?></th><th><?= $tot['cancelled'] ?></th><th></th>
            </tr>
        </tfoot>
    </table>
    </div>
</main>
</body>
</html>
