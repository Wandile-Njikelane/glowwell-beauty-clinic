<?php
// report-day-sheet.php — admin: printable plan for one day.
// For each therapist: shift hours, bookings in time order with customer phone numbers,
// and the free gaps that can still be offered to walk-ins or callers.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/availability.php';
require_once __DIR__ . '/includes/report-helpers.php';
require_admin();

$errors = [];
$date = $_GET['date'] ?? date('Y-m-d');
if (!valid_ymd($date)) {
    $errors[] = 'Please choose a valid date. Showing today instead.';
    $date = date('Y-m-d');
}
$prev = date('Y-m-d', strtotime("$date -1 day"));
$next = date('Y-m-d', strtotime("$date +1 day"));

// Therapists, their shifts and bookings for the day
$sheet = [];
foreach ($conn->query("SELECT staff_id, full_name FROM staff WHERE is_active = 1 ORDER BY full_name") as $s) {
    $sheet[(int)$s['staff_id']] = ['name' => $s['full_name'], 'shifts' => [], 'bookings' => []];
}

$stmt = $conn->prepare("SELECT staff_id, start_time, end_time FROM schedules WHERE work_date = ? ORDER BY start_time");
$stmt->bind_param('s', $date);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $sh) {
    if (isset($sheet[(int)$sh['staff_id']])) {
        $sheet[(int)$sh['staff_id']]['shifts'][] = [time_to_min($sh['start_time']), time_to_min($sh['end_time'])];
    }
}

$stmt = $conn->prepare(
    "SELECT a.appointment_id, a.staff_id, a.appt_time, a.status,
            u.full_name AS customer, u.phone, s.name AS service, s.duration_min, s.price
       FROM appointments a
       JOIN users u    ON u.user_id    = a.user_id
       JOIN services s ON s.service_id = a.service_id
      WHERE a.appt_date = ?
      ORDER BY a.appt_time"
);
$stmt->bind_param('s', $date);
$stmt->execute();
$cancelledToday = 0;
$expected = 0.0;
$bookedTotal = 0;
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
    if ($b['status'] === 'Cancelled') {
        $cancelledToday++;
        continue;
    }
    if (isset($sheet[(int)$b['staff_id']])) {
        $sheet[(int)$b['staff_id']]['bookings'][] = $b;
        $expected += (float)$b['price'];
        $bookedTotal++;
    }
}

// Free gaps inside each shift (at least 30 minutes), between bookings
function free_gaps(array $shifts, array $bookings): array {
    $gaps = [];
    foreach ($shifts as [$shiftStart, $shiftEnd]) {
        $cursor = $shiftStart;
        foreach ($bookings as $b) {
            $start = time_to_min($b['appt_time']);
            $end   = $start + (int)$b['duration_min'];
            if ($end <= $shiftStart || $start >= $shiftEnd) continue; // booking not in this shift
            if ($start - $cursor >= 30) $gaps[] = [$cursor, $start];
            $cursor = max($cursor, $end);
        }
        if ($shiftEnd - $cursor >= 30) $gaps[] = [$cursor, $shiftEnd];
    }
    return $gaps;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Day Sheet <?= e($date) ?> - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1 class="no-print">Reports</h1>
    <?php report_tabs('report-day-sheet.php'); ?>

    <h2>Day sheet: <?= date('l j F Y', strtotime($date)) ?></h2>
    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <form method="get" class="toolbar no-print">
        <div><a class="btn secondary" href="?date=<?= $prev ?>">&larr; Previous day</a></div>
        <label>Date <input type="date" name="date" value="<?= e($date) ?>" onchange="this.form.submit()"></label>
        <div>
            <a class="btn secondary" href="?date=<?= $next ?>">Next day &rarr;</a>
            <a class="btn secondary" href="?date=<?= date('Y-m-d') ?>">Today</a>
            <button type="button" class="btn" onclick="window.print()">Print</button>
        </div>
    </form>

    <div class="kpis">
        <div class="kpi"><span><?= $bookedTotal ?></span><label>Appointments</label></div>
        <div class="kpi"><span><?= money($expected) ?></span><label>Expected takings</label></div>
        <div class="kpi"><span><?= $cancelledToday ?></span><label>Cancelled</label></div>
    </div>

    <?php foreach ($sheet as $t): ?>
        <section class="day-block">
            <h3><?= e($t['name']) ?>
                <small class="muted">
                    <?php if (!$t['shifts']): ?>
                        · not rostered
                    <?php else: ?>
                        · <?= implode(', ', array_map(function ($s) { return min_to_time($s[0]) . '–' . min_to_time($s[1]); }, $t['shifts'])) ?>
                    <?php endif; ?>
                </small>
            </h3>

            <?php if (!$t['bookings']): ?>
                <p class="muted"><?= $t['shifts'] ? 'No bookings yet. The whole shift is free.' : 'No bookings.' ?></p>
            <?php else: ?>
                <table>
                    <thead><tr><th>Time</th><th>Customer</th><th>Phone</th><th>Service</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($t['bookings'] as $b):
                        $start = time_to_min($b['appt_time']); ?>
                        <tr>
                            <td><?= min_to_time($start) ?>–<?= min_to_time($start + (int)$b['duration_min']) ?></td>
                            <td><?= e($b['customer']) ?></td>
                            <td><?= e($b['phone']) ?></td>
                            <td><?= e($b['service']) ?></td>
                            <td><span class="badge <?= strtolower($b['status']) ?>"><?= e($b['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php if ($t['shifts'] && $t['bookings']):
                $gaps = free_gaps($t['shifts'], $t['bookings']); ?>
                <p class="muted">Free:
                    <?= $gaps ? implode(', ', array_map(function ($g) { return min_to_time($g[0]) . '–' . min_to_time($g[1]); }, $gaps)) : 'fully booked' ?>
                </p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</main>
</body>
</html>
