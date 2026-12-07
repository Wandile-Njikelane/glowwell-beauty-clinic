<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php'; 
require_admin();

$stats = [];
$stats['customers'] = $conn->query("SELECT COUNT(*) c FROM users WHERE role='customer' AND is_active=1")->fetch_assoc()['c'];
$stats['completed'] = $conn->query("SELECT COUNT(*) c FROM appointments WHERE status='Completed'")->fetch_assoc()['c'];

// Calculate Revenue
$revenueQuery = $conn->query("
    SELECT SUM(s.price) as total_revenue 
    FROM appointments a 
    JOIN services s ON a.service_id = s.service_id 
    WHERE a.status = 'Completed'
")->fetch_assoc();
$total_revenue = $revenueQuery['total_revenue'] ?? 0;

// Prepare Chart Data
$chartData = [];
$chartLabels = [];
$popQuery = $conn->query("
    SELECT s.name, COUNT(a.appointment_id) as count 
    FROM appointments a 
    JOIN services s ON a.service_id = s.service_id 
    GROUP BY s.service_id 
    ORDER BY count DESC LIMIT 5
");
while($row = $popQuery->fetch_assoc()) {
    $chartLabels[] = $row['name'];
    $chartData[] = $row['count'];
}

// ---------- Master Schedule filters ----------
// Read from the URL (?from=&to=&status=&staff=&q=), so a filtered view can be bookmarked
// and the Edit page can send the admin back to the same list.
require_once __DIR__ . '/includes/report-helpers.php'; // report_range()
require_once __DIR__ . '/includes/pagination.php';     // paginate(), pagination_bar()

$statuses = ['Pending', 'Confirmed', 'Completed', 'Cancelled'];
$filterErrors = [];
$today = date('Y-m-d');

// Default view: today and the next 13 days
[$fFrom, $fTo] = report_range($today, date('Y-m-d', strtotime('+13 days')), $filterErrors);
$fStatus = in_array($_GET['status'] ?? '', $statuses, true) ? $_GET['status'] : '';
$fStaff  = (int)(filter_input(INPUT_GET, 'staff', FILTER_VALIDATE_INT) ?: 0);
$fSearch = substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$fAttention = ($_GET['attention'] ?? '') === '1'; // only bookings that need attention (see below)
$fOpenPast  = ($_GET['open_past'] ?? '') === '1'; // only past bookings that were never closed off

$filters = ['from' => $fFrom, 'to' => $fTo, 'status' => $fStatus, 'staff' => $fStaff, 'q' => $fSearch,
            'attention' => $fAttention ? 1 : '', 'open_past' => $fOpenPast ? 1 : ''];

// "Not closed off": the appointment time has passed but it is still Pending or Confirmed.
// Only Completed visits count as revenue, so the admin should mark each one Completed or Cancelled.
const OPEN_PAST_SQL = "TIMESTAMP(a.appt_date, a.appt_time) <= NOW() AND a.status IN ('Pending', 'Confirmed')";
$openPast = $conn->query("SELECT COUNT(*) AS c, MIN(a.appt_date) AS first FROM appointments a WHERE " . OPEN_PAST_SQL)->fetch_assoc();
$openPastTotal = (int)$openPast['c'];

// "Needs attention": an upcoming, active booking whose therapist no longer offers that service
// (the admin unticked it on the Staff or Staff Services page) or is no longer active.
// These bookings are kept, because the customer was promised them, but the admin should decide
// per booking: keep it, move it to another therapist, or cancel it.
const NEEDS_ATTENTION_SQL = "a.appt_date >= CURDATE()
    AND a.status IN ('Pending', 'Confirmed')
    AND NOT EXISTS (SELECT 1 FROM staff_services ss JOIN staff x ON x.staff_id = ss.staff_id
                     WHERE ss.staff_id = a.staff_id AND ss.service_id = a.service_id AND x.is_active = 1)";
$attentionTotal = (int)$conn->query("SELECT COUNT(*) AS c FROM appointments a WHERE " . NEEDS_ATTENTION_SQL)->fetch_assoc()['c'];

// Dashboard link with the current filters, some of them replaced by $changes.
// $jump adds "#schedule" so the browser scrolls straight to the table.
function schedule_url(array $filters, array $changes = [], bool $jump = true): string {
    $query = array_filter(array_merge($filters, $changes), function ($v) {
        return $v !== '' && $v !== 0 && $v !== null;
    });
    return 'dashboard.php' . ($query ? '?' . http_build_query($query) : '') . ($jump ? '#schedule' : '');
}

// Conditions shared by the status counts and the list (status itself is added to the list only)
$where  = "a.appt_date BETWEEN ? AND ?";
$types  = 'ss';
$params = [$fFrom, $fTo];
if ($fStaff > 0) {
    $where .= " AND a.staff_id = ?";
    $types .= 'i';
    $params[] = $fStaff;
}
if ($fSearch !== '') {
    // Customer name only (part of the name is enough, e.g. "dube")
    $where .= " AND u.full_name LIKE ?";
    $like = '%' . addcslashes($fSearch, '%_\\') . '%';
    $types .= 's';
    $params[] = $like;
}
if ($fAttention) {
    $where .= " AND " . NEEDS_ATTENTION_SQL;
}
if ($fOpenPast) {
    $where .= " AND " . OPEN_PAST_SQL;
}

// How many bookings of each status match the period, staff and search
$countStmt = $conn->prepare(
    "SELECT a.status, COUNT(*) AS n
       FROM appointments a
       JOIN users u ON u.user_id = a.user_id
      WHERE $where
      GROUP BY a.status"
);
$countStmt->bind_param($types, ...$params);
$countStmt->execute();
$statusCounts = array_fill_keys($statuses, 0);
foreach ($countStmt->get_result() as $row) {
    $statusCounts[$row['status']] = (int)$row['n'];
}
$matching = $fStatus !== '' ? $statusCounts[$fStatus] : array_sum($statusCounts);

// Paging: 20 per page from ?page=N (changing a filter starts again at page 1)
$pg   = paginate($matching);
$page = $pg['page'];

// The bookings on this page, in time order
if ($fStatus !== '') {
    $where .= " AND a.status = ?";
    $types .= 's';
    $params[] = $fStatus;
}
$types .= 'ii';
array_push($params, $pg['per_page'], $pg['offset']);
$listStmt = $conn->prepare(
    "SELECT a.appointment_id, u.full_name AS customer, u.phone, s.name AS service, st.full_name AS staff,
            a.appt_date, a.appt_time, a.status,
            (" . NEEDS_ATTENTION_SQL . ") AS needs_attention
       FROM appointments a
       JOIN users u    ON u.user_id    = a.user_id
       JOIN services s ON s.service_id = a.service_id
       JOIN staff st   ON st.staff_id  = a.staff_id
      WHERE $where
      ORDER BY a.appt_date, a.appt_time, st.full_name, a.appointment_id
      LIMIT ? OFFSET ?"
);
$listStmt->bind_param($types, ...$params);
$listStmt->execute();
$bookings = $listStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$staffOptions = $conn->query("SELECT staff_id, full_name FROM staff ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);

// "Show them": every upcoming booking that needs attention, a year ahead, other filters cleared
$attentionUrl = schedule_url(['from' => $today, 'to' => date('Y-m-d', strtotime('+1 year')), 'attention' => 1]);
// "Show them" for past bookings never closed off: from the oldest one up to today
$openPastUrl = schedule_url(['from' => $openPast['first'] ?? $today, 'to' => $today, 'open_past' => 1]);

// Quick date ranges (they keep the status, staff and search filters)
$presets = [
    'Today'        => [$today, $today],
    'Next 7 days'  => [$today, date('Y-m-d', strtotime('+6 days'))],
    'This month'   => [date('Y-m-01'), date('Y-m-t')],
    'Last 30 days' => [date('Y-m-d', strtotime('-30 days')), $today],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Admin Dashboard & Analytics</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container wide">
    <h1>Business Overview</h1>
    <?php show_flash(); ?>

    <div class="kpis">
        <div class="kpi"><span><?= (int)$stats['customers'] ?></span><label>Active Customers</label></div>
        <div class="kpi"><span><?= (int)$stats['completed'] ?></span><label>Total Completed</label></div>
        <div class="kpi"><span>R<?= number_format($total_revenue, 2) ?></span><label>Total Revenue</label></div>
    </div>

    <div class="analytics-grid">
        <div class="chart-card">
            <h3>Top 5 Most Popular Services</h3>
            <canvas id="popularServicesChart"></canvas>
        </div>
    </div>

    <h2 id="schedule">Master Schedule</h2>

    <?php if ($fAttention): ?>
        <p class="attention">
            <strong>Showing only bookings that need attention:</strong> the therapist no longer offers that service.
            Open each one with <em>Edit</em> to keep it, move it to another therapist, or cancel it.
            <a href="dashboard.php#schedule">Show all bookings</a>
        </p>
    <?php elseif ($attentionTotal > 0): ?>
        <p class="attention">
            <strong>⚠ <?= $attentionTotal ?> upcoming booking<?= $attentionTotal === 1 ? ' is' : 's are' ?> with a therapist who no longer offers that service.</strong>
            The customers still expect them, so decide for each one: keep it, move it, or cancel it.
            <a href="<?= e($attentionUrl) ?>">Show them</a>
        </p>
    <?php endif; ?>

    <?php if ($fOpenPast): ?>
        <p class="attention">
            <strong>Showing only past bookings that were never closed off.</strong>
            Open each one with <em>Close off</em> and mark it Completed (the visit happened) or Cancelled (no-show).
            <a href="dashboard.php#schedule">Show all bookings</a>
        </p>
    <?php elseif ($openPastTotal > 0): ?>
        <p class="attention">
            <strong>⚠ <?= $openPastTotal ?> past booking<?= $openPastTotal === 1 ? ' was' : 's were' ?> never closed off</strong>
            (still Pending or Confirmed after the appointment time). Only Completed visits count as revenue.
            <a href="<?= e($openPastUrl) ?>">Show them</a>
        </p>
    <?php endif; ?>

    <form method="get" action="dashboard.php#schedule" class="toolbar no-print" id="scheduleFilters">
        <label>From <input type="date" name="from" value="<?= e($fFrom) ?>"></label>
        <label>To <input type="date" name="to" value="<?= e($fTo) ?>"></label>
        <?php // Status is chosen with the status buttons below the form; this keeps that choice when filtering ?>
        <?php if ($fStatus !== ''): ?><input type="hidden" name="status" value="<?= e($fStatus) ?>"><?php endif; ?>
        <?php if ($fAttention): ?><input type="hidden" name="attention" value="1"><?php endif; ?>
        <?php if ($fOpenPast): ?><input type="hidden" name="open_past" value="1"><?php endif; ?>
        <label>Staff
            <select name="staff">
                <option value="0">All staff</option>
                <?php foreach ($staffOptions as $s): ?>
                    <option value="<?= (int)$s['staff_id'] ?>" <?= (int)$s['staff_id'] === $fStaff ? 'selected' : '' ?>><?= e($s['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Customer
            <input type="search" name="q" value="<?= e($fSearch) ?>" placeholder="Name" maxlength="100">
        </label>
        <div>
            <button class="btn">Filter</button>
            <a class="btn secondary" href="dashboard.php#schedule">Reset</a>
        </div>
    </form>

    <p class="quick-filters no-print">
        Quick:
        <?php foreach ($presets as $label => [$pFrom, $pTo]): ?>
            <a href="<?= e(schedule_url($filters, ['from' => $pFrom, 'to' => $pTo])) ?>"
               class="<?= $pFrom === $fFrom && $pTo === $fTo ? 'active' : '' ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </p>

    <?php foreach ($filterErrors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <p class="status-counts">
        <strong><?= $matching ?></strong> booking<?= $matching === 1 ? '' : 's' ?>,
        <?= date('d M Y', strtotime($fFrom)) ?><?= $fFrom !== $fTo ? ' to ' . date('d M Y', strtotime($fTo)) : '' ?>
        <span class="no-print">
            · <a href="<?= e(schedule_url($filters, ['status' => ''])) ?>" class="badge all count-link <?= $fStatus === '' ? 'active' : '' ?>"><?= array_sum($statusCounts) ?> All</a>
            <?php foreach ($statusCounts as $st => $n): ?>
                <a href="<?= e(schedule_url($filters, ['status' => $st])) ?>"
                   class="badge <?= strtolower($st) ?> count-link <?= $st === $fStatus ? 'active' : '' ?>"><?= $n ?> <?= $st ?></a>
            <?php endforeach; ?>
        </span>
    </p>

    <?php if (!$bookings): ?>
        <p class="muted">No bookings match these filters. Try a wider date range or <a href="dashboard.php#schedule">reset the filters</a>.</p>
    <?php else: ?>
        <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Time</th>
                    <th>Customer</th>
                    <th>Service</th>
                    <th>Staff</th>
                    <th>Status</th>
                    <th class="no-print">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bookings as $r): ?>
                    <tr>
                        <td><?= date('D d M Y', strtotime($r['appt_date'])) ?></td>
                        <td><?= date('H:i', strtotime($r['appt_time'])) ?></td>
                        <td><?= e($r['customer']) ?><br><small class="muted"><?= e($r['phone']) ?></small></td>
                        <td><?= e($r['service']) ?></td>
                        <td>
                            <?= e($r['staff']) ?>
                            <?php if ((int)$r['needs_attention'] === 1): ?>
                                <br><span class="attention-tag" title="This therapist no longer offers this service">⚠ No longer offers this</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge <?= strtolower($r['status']) ?>"><?= e($r['status']) ?></span></td>
                        <td class="no-print">
                            <?php // "return" brings the admin back to this same filtered list after saving ?>
                            <?php // Completed bookings are locked, so they only get a read-only "View" ?>
                            <a class="btn small secondary"
                               href="<?= BASE_URL ?>appointment-edit.php?<?= e(http_build_query(['id' => (int)$r['appointment_id'], 'return' => schedule_url($filters, ['page' => $page > 1 ? $page : null], false)])) ?>"><?php
                                // Same rules as appointment-edit.php: what the admin can still do with this booking
                                $past = strtotime($r['appt_date'] . ' ' . $r['appt_time']) <= time();
                                echo $r['status'] === 'Completed' || ($past && $r['status'] === 'Cancelled') ? 'View'
                                   : ($past ? 'Close off' : 'Edit');
                            ?></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <?php pagination_bar($pg, 'schedule'); ?>
    <?php endif; ?>
</main>

<script>
    // Changing a dropdown filters straight away (no need to press Filter)
    document.querySelectorAll('#scheduleFilters select').forEach(function (select) {
        select.addEventListener('change', function () { select.form.submit(); });
    });

    // Bar colour comes from the stylesheet's --brand variable, so the chart matches the site
    const brand = getComputedStyle(document.documentElement).getPropertyValue('--brand').trim();
    const ctx = document.getElementById('popularServicesChart').getContext('2d');
    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: <?= json_encode($chartLabels) ?>,
            datasets: [{
                label: 'Bookings',
                data: <?= json_encode($chartData) ?>,
                backgroundColor: brand,
                borderRadius: 5
            }]
        },
        options: { responsive: true, plugins: { legend: { display: false } } }
    });
</script>
</body>
</html>
