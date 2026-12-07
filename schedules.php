<?php
// schedules.php — admin: maintain staff working shifts (Create, Read, Update, Delete).
// Customers can only book inside a shift (see includes/availability.php), so this page
// is also where the admin frees up or blocks time when a client needs to reschedule.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/availability.php';
require_admin();

$errors = [];

// Active staff for the dropdowns
$staffList = $conn->query("SELECT staff_id, full_name FROM staff WHERE is_active = 1 ORDER BY full_name")
                  ->fetch_all(MYSQLI_ASSOC);
$staffIds  = array_map('intval', array_column($staffList, 'staff_id'));

// ---------- Repeating a new shift ----------
const REPEAT_OPTIONS = [
    'none'     => 'No repeat',
    'weekly'   => 'Every week (same weekday)',
    'workdays' => 'Every working day (Mon–Sat)',
    'days'     => 'Chosen days',
];
const WEEKDAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']; // ISO numbers
const MAX_REPEAT_DAYS = 182; // about 26 weeks, so one click can't create hundreds of shifts

// Every date a new shift should be added on, from the start date up to $until (inclusive).
// weekly = same weekday as the start date; workdays = Mon–Sat; days = the ticked weekdays.
function repeat_dates(string $start, string $repeat, string $until, array $days): array {
    if ($repeat === 'none') {
        return [$start];
    }
    $startDay = (int)date('N', strtotime($start));
    $dates = [];
    for ($d = strtotime($start); $d <= strtotime($until); $d = strtotime('+1 day', $d)) {
        $weekday = (int)date('N', $d);
        if (($repeat === 'weekly' && $weekday === $startDay)
            || ($repeat === 'workdays' && $weekday <= 6)
            || ($repeat === 'days' && in_array($weekday, $days, true))) {
            $dates[] = date('Y-m-d', $d);
        }
    }
    return $dates;
}

// Reads and validates the shift fields from the form.
// Returns ['staff_id', 'work_date', 'start_time', 'end_time'] and adds messages to $errors.
function read_shift_form(array $staffIds, array &$errors): array {
    $staffId = (int)(filter_input(INPUT_POST, 'staff_id', FILTER_VALIDATE_INT) ?: 0);
    $date    = trim($_POST['work_date'] ?? '');
    $start   = substr(trim($_POST['start_time'] ?? ''), 0, 5);
    $end     = substr(trim($_POST['end_time'] ?? ''), 0, 5);

    if (!in_array($staffId, $staffIds, true)) {
        $errors[] = 'Please choose a staff member.';
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
        $errors[] = 'Please enter a valid work date.';
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
        $errors[] = 'Please enter a start and an end time.';
    } elseif ($start >= $end) {
        $errors[] = 'The end time must be after the start time.';
    }
    return ['staff_id' => $staffId, 'work_date' => $date, 'start_time' => $start, 'end_time' => $end];
}

// True if the staff member already has another shift that overlaps these hours
function shift_overlaps(mysqli $conn, array $shift, int $ignoreId = 0): bool {
    $stmt = $conn->prepare(
        "SELECT 1 FROM schedules
          WHERE staff_id = ? AND work_date = ?
            AND start_time < ? AND end_time > ?
            AND schedule_id <> ?
          LIMIT 1"
    );
    $stmt->bind_param('isssi', $shift['staff_id'], $shift['work_date'], $shift['end_time'], $shift['start_time'], $ignoreId);
    $stmt->execute();
    return $stmt->get_result()->num_rows > 0;
}

// Number of active bookings inside $old that would no longer fit if the shift
// became $new (pass null when the shift is being deleted).
function stranded_bookings(mysqli $conn, array $old, ?array $new): int {
    $oldStart = time_to_min($old['start_time']);
    $oldEnd   = time_to_min($old['end_time']);
    $count    = 0;
    foreach (get_busy_periods($conn, (int)$old['staff_id'], $old['work_date']) as [$bStart, $bEnd]) {
        if ($bStart < $oldStart || $bEnd > $oldEnd) {
            continue; // booking belongs to a different shift that day
        }
        $stillFits = $new !== null
            && $new['staff_id'] === (int)$old['staff_id']
            && $new['work_date'] === $old['work_date']
            && $bStart >= time_to_min($new['start_time'])
            && $bEnd <= time_to_min($new['end_time']);
        if (!$stillFits) {
            $count++;
        }
    }
    return $count;
}

function load_shift(mysqli $conn, int $id): ?array {
    $stmt = $conn->prepare("SELECT schedule_id, staff_id, work_date, start_time, end_time FROM schedules WHERE schedule_id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// ---------- Handle form submissions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $shift = read_shift_form($staffIds, $errors);

        // Repeat pattern (only when adding): which days, and until when
        $repeat = array_key_exists($_POST['repeat'] ?? '', REPEAT_OPTIONS) ? $_POST['repeat'] : 'none';
        $until  = trim($_POST['until'] ?? '');
        $days   = array_values(array_intersect(array_map('intval', (array)($_POST['days'] ?? [])), array_keys(WEEKDAYS)));
        if (!$errors && $repeat !== 'none') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)
                || !checkdate((int)substr($until, 5, 2), (int)substr($until, 8, 2), (int)substr($until, 0, 4))) {
                $errors[] = 'Please choose the date to repeat until.';
            } elseif ($until < $shift['work_date']) {
                $errors[] = 'The "Until" date must be on or after the start date.';
            } elseif ((strtotime($until) - strtotime($shift['work_date'])) / 86400 > MAX_REPEAT_DAYS) {
                $errors[] = 'Shifts can be repeated for at most 26 weeks at a time. Choose an earlier "Until" date.';
            } elseif ($repeat === 'days' && !$days) {
                $errors[] = 'Please tick at least one day to repeat on.';
            }
        }
        $dates = $errors ? [] : repeat_dates($shift['work_date'], $repeat, $until, $days);
        if (!$errors && !$dates) {
            $errors[] = 'None of the ticked days fall between the start date and the "Until" date.';
        }

        if (!$errors) {
            $added = [];
            $skipped = 0;
            $ins = $conn->prepare("INSERT INTO schedules (staff_id, work_date, start_time, end_time) VALUES (?, ?, ?, ?)");
            foreach ($dates as $date) {
                $day = $shift;
                $day['work_date'] = $date;
                if (shift_overlaps($conn, $day)) {
                    $skipped++;       // they already work during those hours that day
                    continue;
                }
                $ins->bind_param('isss', $day['staff_id'], $day['work_date'], $day['start_time'], $day['end_time']);
                $ins->execute();
                $added[] = $date;
            }
            if (!$added) {
                $errors[] = count($dates) === 1
                    ? 'No shift was added: this staff member already works during those hours.'
                    : 'No shifts were added: this staff member already works during those hours on every chosen day.';
            } else {
                $n = count($added);
                $msg = $n === 1
                    ? 'Shift added for ' . date('D d M Y', strtotime($added[0])) . '.'
                    : "$n shifts added (" . date('D d M', strtotime($added[0])) . ' – ' . date('D d M Y', strtotime(end($added))) . ').';
                if ($skipped) {
                    $msg .= " $skipped day(s) skipped because they overlap an existing shift.";
                }
                set_flash('success', $msg);
                header('Location: schedules.php');
                exit;
            }
        }
    }

    if ($action === 'update') {
        $id  = (int)(filter_input(INPUT_POST, 'schedule_id', FILTER_VALIDATE_INT) ?: 0);
        $old = load_shift($conn, $id);
        $shift = read_shift_form($staffIds, $errors);
        if (!$old) {
            $errors[] = 'That shift could not be found. It may have been deleted.';
        } elseif (!$errors) {
            if (shift_overlaps($conn, $shift, $id)) {
                $errors[] = 'This staff member already has another shift during those hours.';
            } elseif ($n = stranded_bookings($conn, $old, $shift)) {
                $errors[] = "$n booking(s) in this shift would fall outside the new hours. Reschedule them on the Dashboard first.";
            } else {
                $upd = $conn->prepare("UPDATE schedules SET staff_id = ?, work_date = ?, start_time = ?, end_time = ? WHERE schedule_id = ?");
                $upd->bind_param('isssi', $shift['staff_id'], $shift['work_date'], $shift['start_time'], $shift['end_time'], $id);
                try {
                    $upd->execute();
                    set_flash('success', 'Shift updated.');
                    header('Location: schedules.php');
                    exit;
                } catch (mysqli_sql_exception $e) {
                    error_log('Shift update failed: ' . $e->getMessage());
                    $errors[] = $e->getCode() === 1062
                        ? 'This staff member already has a shift starting at that time.'
                        : 'Sorry, the shift could not be saved. Please try again.';
                }
            }
        }
        $editShift = ['schedule_id' => $id] + $shift; // keep the form filled in after an error
    }

    if ($action === 'delete') {
        $id  = (int)(filter_input(INPUT_POST, 'schedule_id', FILTER_VALIDATE_INT) ?: 0);
        $old = load_shift($conn, $id);
        if (!$old) {
            set_flash('error', 'That shift could not be found. It may already have been deleted.');
        } elseif ($n = stranded_bookings($conn, $old, null)) {
            set_flash('error', "This shift has $n active booking(s). Reschedule or cancel them on the Dashboard before deleting the shift.");
        } else {
            $del = $conn->prepare("DELETE FROM schedules WHERE schedule_id = ?");
            $del->bind_param('i', $id);
            $del->execute();
            set_flash('success', 'Shift deleted.');
        }
        header('Location: schedules.php');
        exit;
    }
}

// ---------- Shift being edited (?edit=ID) ----------
if (!isset($editShift) && ($editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT))) {
    $editShift = load_shift($conn, $editId);
    if (!$editShift) {
        $errors[] = 'That shift could not be found.';
    }
}
$form = $editShift ?? [
    'schedule_id' => 0,
    'staff_id'    => (int)($_POST['staff_id'] ?? 0),
    'work_date'   => $_POST['work_date'] ?? date('Y-m-d'),
    'start_time'  => $_POST['start_time'] ?? '08:00',
    'end_time'    => $_POST['end_time'] ?? '17:00',
];
$isEdit = !empty($form['schedule_id']);

// Repeat fields (adding only), kept after a failed save; Mon–Sat ticked by default
$formRepeat = array_key_exists($_POST['repeat'] ?? '', REPEAT_OPTIONS) ? $_POST['repeat'] : 'none';
$formUntil  = (string)($_POST['until'] ?? '');
$formDays   = isset($_POST['days']) ? array_map('intval', (array)$_POST['days']) : [1, 2, 3, 4, 5, 6];

// ---------- Filters for the list ----------
$fStaff = (int)(filter_input(INPUT_GET, 'staff', FILTER_VALIDATE_INT) ?: 0);
$fFrom  = $_GET['from'] ?? date('Y-m-d');
$fTo    = $_GET['to'] ?? date('Y-m-d', strtotime('+13 days'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fFrom)) $fFrom = date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fTo))   $fTo   = date('Y-m-d', strtotime('+13 days'));

// How many shifts match, for paging (20 per page)
require_once __DIR__ . '/includes/pagination.php';
$countStmt = $conn->prepare(
    "SELECT COUNT(*) AS c FROM schedules sc
      WHERE sc.work_date BETWEEN ? AND ? AND (? = 0 OR sc.staff_id = ?)"
);
$countStmt->bind_param('ssii', $fFrom, $fTo, $fStaff, $fStaff);
$countStmt->execute();
$pg = paginate((int)$countStmt->get_result()->fetch_assoc()['c']);

// Shifts on this page, with the number of active bookings that start inside each one
$list = $conn->prepare(
    "SELECT sc.schedule_id, sc.staff_id, sc.work_date, sc.start_time, sc.end_time, st.full_name,
            (SELECT COUNT(*) FROM appointments a
              WHERE a.staff_id = sc.staff_id AND a.appt_date = sc.work_date
                AND a.status <> 'Cancelled'
                AND a.appt_time >= sc.start_time AND a.appt_time < sc.end_time) AS bookings
       FROM schedules sc
       JOIN staff st ON st.staff_id = sc.staff_id
      WHERE sc.work_date BETWEEN ? AND ?
        AND (? = 0 OR sc.staff_id = ?)
      ORDER BY sc.work_date, sc.start_time, st.full_name
      LIMIT ? OFFSET ?"
);
$list->bind_param('ssiiii', $fFrom, $fTo, $fStaff, $fStaff, $pg['per_page'], $pg['offset']);
$list->execute();
$shifts = $list->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Staff Schedules - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Staff Schedules</h1>
    <p class="muted">Customers can only book a therapist during a shift listed here. To help a client reschedule, add or extend a shift, then move the booking from the Dashboard.</p>

    <?php show_flash(); ?>
    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <h2><?= $isEdit ? 'Edit shift' : 'Add a shift' ?></h2>
    <form method="post" class="toolbar" id="shiftForm">
        <input type="hidden" name="action" value="<?= $isEdit ? 'update' : 'create' ?>">
        <?php if ($isEdit): ?><input type="hidden" name="schedule_id" value="<?= (int)$form['schedule_id'] ?>"><?php endif; ?>
        <label>Staff member
            <select name="staff_id" required>
                <option value="">-- choose --</option>
                <?php foreach ($staffList as $s): ?>
                    <option value="<?= (int)$s['staff_id'] ?>" <?= (int)$s['staff_id'] === (int)$form['staff_id'] ? 'selected' : '' ?>><?= e($s['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?= $isEdit ? 'Date' : 'Date (or first date)' ?> <input type="date" name="work_date" id="work_date" value="<?= e((string)$form['work_date']) ?>" required></label>
        <label>Start <input type="time" name="start_time" value="<?= e(substr((string)$form['start_time'], 0, 5)) ?>" required></label>
        <label>End <input type="time" name="end_time" value="<?= e(substr((string)$form['end_time'], 0, 5)) ?>" required></label>
        <?php if (!$isEdit): ?>
            <label>Repeat
                <select name="repeat" id="repeat">
                    <?php foreach (REPEAT_OPTIONS as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $value === $formRepeat ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label id="untilField" <?= $formRepeat === 'none' ? 'hidden' : '' ?>>Until
                <input type="date" name="until" id="until" value="<?= e($formUntil) ?>">
            </label>
            <fieldset class="checkbox-list day-picker" id="daysField" <?= $formRepeat === 'days' ? '' : 'hidden' ?>>
                <legend>On these days</legend>
                <?php foreach (WEEKDAYS as $num => $name): ?>
                    <label><input type="checkbox" name="days[]" value="<?= $num ?>" <?= in_array($num, $formDays, true) ? 'checked' : '' ?>> <?= $name ?></label>
                <?php endforeach; ?>
            </fieldset>
            <p class="muted repeat-preview" id="repeatPreview" aria-live="polite"></p>
        <?php endif; ?>
        <div>
            <button class="btn"><?= $isEdit ? 'Save changes' : 'Add shift' ?></button>
            <?php if ($isEdit): ?><a class="btn secondary" href="schedules.php">Cancel</a><?php endif; ?>
        </div>
    </form>

    <h2 id="shifts">Shifts</h2>
    <form method="get" class="toolbar no-print">
        <label>Staff member
            <select name="staff">
                <option value="0">All staff</option>
                <?php foreach ($staffList as $s): ?>
                    <option value="<?= (int)$s['staff_id'] ?>" <?= (int)$s['staff_id'] === $fStaff ? 'selected' : '' ?>><?= e($s['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>From <input type="date" name="from" value="<?= e($fFrom) ?>"></label>
        <label>To <input type="date" name="to" value="<?= e($fTo) ?>"></label>
        <div><button class="btn secondary">Show</button></div>
    </form>

    <?php if (!$shifts): ?>
        <p class="muted">No shifts in this period. Add one above.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>Date</th><th>Staff member</th><th>Hours</th><th>Bookings</th><th>Actions</th></tr>
            </thead>
            <tbody>
            <?php foreach ($shifts as $sh): ?>
                <tr>
                    <td><?= date('D, d M Y', strtotime($sh['work_date'])) ?></td>
                    <td><?= e($sh['full_name']) ?></td>
                    <td><?= substr($sh['start_time'], 0, 5) ?> – <?= substr($sh['end_time'], 0, 5) ?></td>
                    <td><?= (int)$sh['bookings'] ?></td>
                    <td class="actions">
                        <a class="btn small secondary" href="schedules.php?edit=<?= (int)$sh['schedule_id'] ?>">Edit</a>
                        <form method="post" onsubmit="return confirm('Delete this shift?');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="schedule_id" value="<?= (int)$sh['schedule_id'] ?>">
                            <button class="btn small danger">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php pagination_bar($pg, 'shifts'); ?>
    <?php endif; ?>
</main>

<script>
(function () {
    const form = document.getElementById('shiftForm');
    const repeat = document.getElementById('repeat');           // only on "Add a shift"
    const MAX_DAYS = <?= MAX_REPEAT_DAYS ?>;

    // "2026-11-09" -> Date at midnight UTC (avoids time-zone surprises when adding days)
    function toDate(s) { const p = s.split('-'); return new Date(Date.UTC(+p[0], p[1] - 1, +p[2])); }
    function toText(d) { return d.toISOString().slice(0, 10); }
    function isoWeekday(d) { return d.getUTCDay() || 7; }       // Mon = 1 ... Sun = 7

    // Same rules as repeat_dates() in PHP: the dates a new shift would be added on
    function plannedDates() {
        const first = form.work_date.value, mode = repeat.value, until = form.until.value;
        if (!first) return [];
        if (mode === 'none') return [first];
        if (!until || until < first) return [];
        const ticked = Array.from(form.querySelectorAll('input[name="days[]"]:checked')).map(function (c) { return +c.value; });
        const startDay = isoWeekday(toDate(first));
        const dates = [];
        for (let d = toDate(first); d <= toDate(until); d.setUTCDate(d.getUTCDate() + 1)) {
            const wd = isoWeekday(d);
            if ((mode === 'weekly' && wd === startDay) || (mode === 'workdays' && wd <= 6) || (mode === 'days' && ticked.includes(wd))) {
                dates.push(toText(d));
            }
        }
        return dates;
    }

    // Show only the fields that apply, and preview how many shifts will be added
    function update() {
        if (!repeat) return;
        const mode = repeat.value;
        document.getElementById('untilField').hidden = mode === 'none';
        document.getElementById('daysField').hidden = mode !== 'days';
        if (mode !== 'none' && !form.until.value && form.work_date.value) {
            const d = toDate(form.work_date.value);
            d.setUTCDate(d.getUTCDate() + 27);                  // default: 4 weeks
            form.until.value = toText(d);
        }
        const n = plannedDates().length;
        document.getElementById('repeatPreview').textContent =
            mode === 'none' ? '' : (n ? 'This will add up to ' + n + ' shift' + (n === 1 ? '' : 's') + ' (days that already have a shift are skipped).'
                                      : 'No days match. Check the dates and ticked days.');
    }
    if (repeat) {
        ['change', 'input'].forEach(function (ev) { form.addEventListener(ev, update); });
        update();
    }

    // Checks before saving (the server checks everything again)
    form.addEventListener('submit', function (e) {
        const errors = [];
        const start = form.start_time.value, end = form.end_time.value;
        if (start && end && start >= end) errors.push('The end time must be after the start time.');
        if (repeat && repeat.value !== 'none') {
            const first = form.work_date.value, until = form.until.value;
            if (!until) errors.push('Please choose the date to repeat until.');
            else if (until < first) errors.push('The "Until" date must be on or after the start date.');
            else if ((toDate(until) - toDate(first)) / 86400000 > MAX_DAYS) errors.push('Shifts can be repeated for at most 26 weeks at a time.');
            else if (!plannedDates().length) errors.push('None of the ticked days fall between the start date and the "Until" date.');
        }
        if (errors.length) {
            e.preventDefault();
            alert(errors.join('\n'));
        }
    });
})();
</script>
</body>
</html>
