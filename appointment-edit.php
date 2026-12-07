<?php
// appointment-edit.php — admin: reschedule a booking (therapist, date, time) or change its status.
// Opened from the "Edit"/"View" link in the Dashboard's Master Schedule.
// Completed and past-cancelled bookings are read-only; past open bookings can only be closed off.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/availability.php';
require_once __DIR__ . '/includes/mailer.php';
require_admin();

const STATUSES = ['Pending', 'Confirmed', 'Completed', 'Cancelled'];

$id = (int)(filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT)
         ?: filter_input(INPUT_POST, 'appointment_id', FILTER_VALIDATE_INT)
         ?: 0);

// Where to go afterwards: the filtered dashboard list the admin came from.
// Only dashboard links are accepted, so this can't be used to redirect anywhere else.
$return = $_GET['return'] ?? $_POST['return'] ?? 'dashboard.php';
if (!is_string($return) || !preg_match('/^dashboard\.php(\?[A-Za-z0-9_%&=.+\-]*)?$/', $return)) {
    $return = 'dashboard.php';
}

$stmt = $conn->prepare(
    "SELECT a.appointment_id, a.user_id, a.service_id, a.staff_id, a.appt_date, a.appt_time, a.status,
            u.full_name AS customer, u.email, s.name AS service, s.duration_min, st.full_name AS staff
       FROM appointments a
       JOIN users u    ON u.user_id     = a.user_id
       JOIN services s ON s.service_id  = a.service_id
       JOIN staff st   ON st.staff_id   = a.staff_id
      WHERE a.appointment_id = ?"
);
$stmt->bind_param('i', $id);
$stmt->execute();
$appt = $stmt->get_result()->fetch_assoc();

if (!$appt) {
    set_flash('error', 'That appointment could not be found.');
    header('Location: ' . $return);
    exit;
}

// The booking's therapist may no longer offer this service (unticked on the Staff page after it was booked).
// Such a booking can be kept as it is (e.g. marked Completed) or moved to a therapist who does offer it.
$staffStillOffers = staff_offers_service($conn, (int)$appt['staff_id'], (int)$appt['service_id']);

// ---------- What may still be changed ----------
// "Past" = the appointment's start time has gone by.
//  - Completed (any date): the visit happened and counts as revenue, so it is read-only.
//  - Cancelled and past: there is nothing left to restore, so it is read-only.
//  - Pending/Confirmed and past: can only be closed off, as Completed (the visit happened)
//    or Cancelled (no-show / cancelled on the day). It can't be moved or set back to Pending.
// The page enforces this, and so does the save below (not just hidden in the browser).
$isPast       = strtotime($appt['appt_date'] . ' ' . $appt['appt_time']) <= time();
$lockReason   = $appt['status'] === 'Completed' ? 'completed'
              : ($isPast && $appt['status'] === 'Cancelled' ? 'past-cancelled' : '');
$locked       = $lockReason !== '';
$closeOffOnly = $isPast && in_array($appt['status'], ['Pending', 'Confirmed'], true);

if ($locked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    set_flash('error', $lockReason === 'completed'
        ? "Appointment #$id is completed and can no longer be changed."
        : "Appointment #$id was cancelled and its date has passed, so it can't be restored.");
    header('Location: ' . $return . '#schedule');
    exit;
}

$errors = [];
$form = [
    'staff_id'  => (int)$appt['staff_id'],
    'appt_date' => $appt['appt_date'],
    'appt_time' => substr($appt['appt_time'], 0, 5),
    'status'    => $appt['status'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = [
        'staff_id'  => (int)(filter_input(INPUT_POST, 'staff_id', FILTER_VALIDATE_INT) ?: 0),
        'appt_date' => trim($_POST['appt_date'] ?? ''),
        'appt_time' => substr(trim($_POST['appt_time'] ?? ''), 0, 5),
        'status'    => $_POST['status'] ?? '',
    ];

    if ($form['staff_id'] <= 0) {
        $errors[] = 'Please choose a therapist.';
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $form['appt_date'])
        || !checkdate((int)substr($form['appt_date'], 5, 2), (int)substr($form['appt_date'], 8, 2), (int)substr($form['appt_date'], 0, 4))) {
        $errors[] = 'Please enter a valid date.';
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $form['appt_time'])) {
        $errors[] = 'Please enter a valid time.';
    }
    if (!in_array($form['status'], STATUSES, true)) {
        $errors[] = 'Please choose a valid status.';
    }
    // A visit can only be marked Completed once it has started (no revenue counted in advance)
    if (!$errors && $form['status'] === 'Completed'
        && strtotime($form['appt_date'] . ' ' . $form['appt_time']) > time()) {
        $errors[] = 'A booking can only be marked Completed once its appointment time has passed ('
                  . date('D d M Y', strtotime($form['appt_date'])) . ' at ' . $form['appt_time'] . ').';
    }

    $slotChanged = $form['staff_id'] !== (int)$appt['staff_id']
                || $form['appt_date'] !== $appt['appt_date']
                || $form['appt_time'] !== substr($appt['appt_time'], 0, 5);
    $reactivated = $appt['status'] === 'Cancelled' && $form['status'] !== 'Cancelled';

    // A past booking that is still open can only be closed off (see the rules at the top)
    if (!$errors && $closeOffOnly) {
        if ($slotChanged) {
            $errors[] = "This appointment's time has passed, so it can't be moved. Mark it Completed or Cancelled; "
                      . 'if the customer wants another visit, make a new booking.';
        } elseif (!in_array($form['status'], [$appt['status'], 'Completed', 'Cancelled'], true)) {
            $errors[] = 'A past appointment can only be marked Completed (the visit happened) or Cancelled (no-show or cancelled on the day).';
        }
    }

    // Restoring a cancelled booking: the customer may already have rebooked the same service
    if (!$errors && $reactivated
        && ($problem = duplicate_service_problem($conn, (int)$appt['user_id'], (int)$appt['service_id'], $id))) {
        $errors[] = $problem;
    }

    // Only check availability when the booking moves or comes back from Cancelled.
    // A plain status change (e.g. marking a past visit Completed) is always allowed.
    if (!$errors && $form['status'] !== 'Cancelled' && ($slotChanged || $reactivated)) {
        if ($form['appt_date'] < date('Y-m-d')) {
            $errors[] = 'A booking cannot be moved to a date in the past.';
        } elseif (!$staffStillOffers && $form['staff_id'] === (int)$appt['staff_id']) {
            // Keeping the old therapist is fine only while the booking keeps its date and time
            $errors[] = $reactivated
                ? "{$appt['staff']} no longer offers {$appt['service']}, so this cancelled booking can only be restored with a therapist who does."
                : "{$appt['staff']} no longer offers {$appt['service']}, so the booking can only move to a new date or time with a therapist who does. "
                  . "To keep it with {$appt['staff']}, leave the date and time as they are.";
        } elseif ($problem = check_availability($conn, $form['staff_id'], (int)$appt['service_id'],
                                                $form['appt_date'], $form['appt_time'], $id)) {
            $errors[] = $problem;
        }
    }

    if (!$errors) {
        $upd = $conn->prepare(
            "UPDATE appointments SET staff_id = ?, appt_date = ?, appt_time = ?, status = ? WHERE appointment_id = ?"
        );
        $upd->bind_param('isssi', $form['staff_id'], $form['appt_date'], $form['appt_time'], $form['status'], $id);
        try {
            $upd->execute();

            // Let the customer know when their appointment moved
            if ($slotChanged && $form['status'] !== 'Cancelled') {
                $staffName = $conn->query("SELECT full_name FROM staff WHERE staff_id = " . (int)$form['staff_id'])
                                  ->fetch_assoc()['full_name'] ?? 'your therapist';
                send_notification(
                    $appt['email'],
                    'Appointment Rescheduled - GlowWell Beauty Clinic',
                    "Hi {$appt['customer']},\n\n"
                    . "Your {$appt['service']} appointment has been moved.\n\n"
                    . "New date: " . date('l j F Y', strtotime($form['appt_date'])) . "\n"
                    . "New time: {$form['appt_time']}\n"
                    . "Therapist: $staffName\n\n"
                    . "If this time doesn't suit you, please contact us.\n\nGlowWell Beauty Clinic"
                );
            }

            set_flash('success', 'Appointment #' . $id . ' updated' . ($slotChanged ? ' and the customer has been notified.' : '.'));
            header('Location: ' . $return . '#schedule');
            exit;
        } catch (mysqli_sql_exception $e) {
            error_log('Appointment update failed: ' . $e->getMessage());
            $errors[] = $e->getCode() === 1062
                ? 'Another active booking already uses that exact therapist, date and time.'
                : 'Sorry, the appointment could not be saved. Please try again.';
        }
    }
}

// Therapists who offer this service (plus the current one, so the form always shows it)
$opts = $conn->prepare(
    "SELECT DISTINCT s.staff_id, s.full_name
       FROM staff s
       LEFT JOIN staff_services ss ON ss.staff_id = s.staff_id AND ss.service_id = ?
      WHERE (ss.staff_id IS NOT NULL AND s.is_active = 1) OR s.staff_id = ?
      ORDER BY s.full_name"
);
$currentStaff = (int)$appt['staff_id'];
$serviceId    = (int)$appt['service_id'];
$opts->bind_param('ii', $serviceId, $currentStaff);
$opts->execute();
$staffOptions = $opts->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Edit Appointment - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<section class="card">
    <h2><?= $locked ? 'Appointment' : ($closeOffOnly ? 'Close off appointment' : 'Edit appointment') ?> #<?= $id ?></h2>

    <?php if ($locked): ?>
        <?php // Read-only summary (completed, or cancelled and in the past) ?>
        <p class="insight">
            <?php if ($lockReason === 'completed'): ?>
                This visit is <strong>completed</strong> and can no longer be changed. It is counted in the revenue reports.
            <?php else: ?>
                This booking was <strong>cancelled</strong> and its date has passed, so it can't be restored.
                If the customer wants a new visit, make a new booking.
            <?php endif; ?>
        </p>
        <table class="details">
            <tr><th>Customer</th><td><?= e($appt['customer']) ?> (<?= e($appt['email']) ?>)</td></tr>
            <tr><th>Service</th><td><?= e($appt['service']) ?> (<?= (int)$appt['duration_min'] ?> min)</td></tr>
            <tr><th>Therapist</th><td><?= e($appt['staff']) ?></td></tr>
            <tr><th>Date &amp; time</th><td><?= date('l j F Y', strtotime($appt['appt_date'])) ?> at <?= substr($appt['appt_time'], 0, 5) ?></td></tr>
            <tr><th>Status</th><td><span class="badge <?= strtolower($appt['status']) ?>"><?= e($appt['status']) ?></span></td></tr>
            <?php if ($lockReason === 'completed'): ?>
                <tr><th>Receipt</th><td>#GW-<?= str_pad((string)$id, 5, '0', STR_PAD_LEFT) ?></td></tr>
            <?php endif; ?>
        </table>
        <a class="btn secondary" href="<?= e($return) ?>#schedule">Back to dashboard</a>

    <?php elseif ($closeOffOnly): ?>
        <?php // Past and still open: only the status can change, to Completed or Cancelled ?>
        <p class="attention">
            <strong>This appointment's time has passed</strong> and it is still <?= e(strtolower($appt['status'])) ?>.
            Close it off: choose <strong>Completed</strong> if the visit happened (it then counts as revenue),
            or <strong>Cancelled</strong> for a no-show or a cancellation on the day.
        </p>

        <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

        <table class="details">
            <tr><th>Customer</th><td><?= e($appt['customer']) ?> (<?= e($appt['email']) ?>)</td></tr>
            <tr><th>Service</th><td><?= e($appt['service']) ?> (<?= (int)$appt['duration_min'] ?> min)</td></tr>
            <tr><th>Therapist</th><td><?= e($appt['staff']) ?></td></tr>
            <tr><th>Date &amp; time</th><td><?= date('l j F Y', strtotime($appt['appt_date'])) ?> at <?= substr($appt['appt_time'], 0, 5) ?></td></tr>
        </table>

        <form method="post">
            <input type="hidden" name="appointment_id" value="<?= $id ?>">
            <input type="hidden" name="return" value="<?= e($return) ?>">
            <?php // Therapist, date and time are fixed; they are sent unchanged ?>
            <input type="hidden" name="staff_id" value="<?= (int)$appt['staff_id'] ?>">
            <input type="hidden" name="appt_date" value="<?= e($appt['appt_date']) ?>">
            <input type="hidden" name="appt_time" value="<?= e(substr($appt['appt_time'], 0, 5)) ?>">
            <label>Status
                <select name="status">
                    <?php foreach (array_unique([$appt['status'], 'Completed', 'Cancelled']) as $st): ?>
                        <option <?= $st === $form['status'] ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn">Save</button>
            <a class="btn secondary" href="<?= e($return) ?>#schedule">Back to dashboard</a>
        </form>

    <?php else: ?>
    <p class="muted">
        <strong><?= e($appt['customer']) ?></strong> (<?= e($appt['email']) ?>) ·
        <?= e($appt['service']) ?> (<?= (int)$appt['duration_min'] ?> min) ·
        currently <?= date('D d M Y', strtotime($appt['appt_date'])) ?> at <?= substr($appt['appt_time'], 0, 5) ?>
        with <?= e($appt['staff']) ?>
    </p>

    <?php if (!$staffStillOffers): ?>
        <p class="attention">
            <strong>⚠ <?= e($appt['staff']) ?> no longer offers <?= e($appt['service']) ?>.</strong>
            The customer still expects this booking. You can keep it as it is (and still change its status, e.g. to Completed),
            move it to a therapist who offers <?= e($appt['service']) ?>, or cancel it.
        </p>
    <?php endif; ?>

    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <form method="post" data-exclude-id="<?= $id ?>" data-availability-url="api/availability.php">
        <input type="hidden" name="appointment_id" value="<?= $id ?>">
        <input type="hidden" name="return" value="<?= e($return) ?>">
        <input type="hidden" id="service_id" value="<?= $serviceId ?>">

        <label>Therapist
            <select name="staff_id" id="staff_id" required>
                <?php foreach ($staffOptions as $s):
                    // The booking's own therapist stays in the list even if they no longer offer the service
                    $legacy = (int)$s['staff_id'] === $currentStaff && !$staffStillOffers; ?>
                    <option value="<?= (int)$s['staff_id'] ?>"
                            <?= (int)$s['staff_id'] === $form['staff_id'] ? 'selected' : '' ?>
                            <?= $legacy ? 'data-legacy="1"' : '' ?>><?= e($s['full_name']) ?><?= $legacy ? ' (no longer offers this service)' : '' ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Date <input type="date" name="appt_date" id="appt_date" value="<?= e($form['appt_date']) ?>" required></label>
        <label>Time <input type="time" name="appt_time" id="appt_time" value="<?= e($form['appt_time']) ?>" required></label>
        <label>Status
            <select name="status">
                <?php foreach (STATUSES as $st): ?>
                    <option <?= $st === $form['status'] ? 'selected' : '' ?>><?= $st ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <button class="btn">Save changes</button>
        <a class="btn secondary" href="<?= e($return) ?>#schedule">Back to dashboard</a>
    </form>
    <?php endif; ?>
</section>

<?php if (!$locked && !$closeOffOnly): ?><script src="<?= BASE_URL ?>assets/js/booking.js"></script><?php endif; ?>
</body>
</html>
