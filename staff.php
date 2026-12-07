<?php
// staff.php — admin: add therapists, edit their details and services, and deactivate staff who leave.
// Staff are deactivated rather than deleted, so their past bookings and the reports stay intact.
// Inactive staff can't be booked, and they don't appear on the booking form, Schedules or Staff Services.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pagination.php';
require_admin();

$errors = [];
$services   = $conn->query("SELECT service_id, name FROM services ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$serviceIds = array_map('intval', array_column($services, 'service_id'));

// Reads and validates the staff form. Adds messages to $errors.
function read_staff_form(array $serviceIds, array &$errors): array {
    $form = [
        'full_name' => trim($_POST['full_name'] ?? ''),
        'email'     => trim($_POST['email'] ?? ''),
        'phone'     => trim($_POST['phone'] ?? ''),
        'specialty' => trim($_POST['specialty'] ?? ''),
        // ticked services, keeping only real service IDs
        'services'  => array_values(array_intersect(array_map('intval', (array)($_POST['services'] ?? [])), $serviceIds)),
    ];
    if ($form['full_name'] === '' || strlen($form['full_name']) > 100) {
        $errors[] = 'Please enter the staff member\'s full name (up to 100 characters).';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || strlen($form['email']) > 120) {
        $errors[] = 'Please enter a valid work email address.';
    }
    if (!preg_match('/^[0-9+\s-]{7,20}$/', $form['phone'])) {
        $errors[] = 'Please enter a valid phone number (7-20 digits; spaces, + and - allowed).';
    }
    if (strlen($form['specialty']) > 100) {
        $errors[] = 'The specialty can be at most 100 characters.';
    }
    return $form;
}

function load_staff(mysqli $conn, int $id): ?array {
    $stmt = $conn->prepare("SELECT staff_id, full_name, email, phone, specialty, is_active FROM staff WHERE staff_id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// True if another staff member already uses this email
function email_taken(mysqli $conn, string $email, int $exceptId = 0): bool {
    $stmt = $conn->prepare("SELECT 1 FROM staff WHERE email = ? AND staff_id <> ?");
    $stmt->bind_param('si', $email, $exceptId);
    $stmt->execute();
    return $stmt->get_result()->num_rows > 0;
}

// Replaces the services a staff member offers
function save_services(mysqli $conn, int $staffId, array $ids): void {
    $del = $conn->prepare("DELETE FROM staff_services WHERE staff_id = ?");
    $del->bind_param('i', $staffId);
    $del->execute();
    $ins = $conn->prepare("INSERT INTO staff_services (staff_id, service_id) VALUES (?, ?)");
    foreach ($ids as $serviceId) {
        $ins->bind_param('ii', $staffId, $serviceId);
        $ins->execute();
    }
}

// Pending or confirmed bookings from today onwards
function upcoming_bookings(mysqli $conn, int $staffId): int {
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS c FROM appointments
          WHERE staff_id = ? AND appt_date >= CURDATE() AND status IN ('Pending', 'Confirmed')"
    );
    $stmt->bind_param('i', $staffId);
    $stmt->execute();
    return (int)$stmt->get_result()->fetch_assoc()['c'];
}

// Master Schedule filtered to one staff member's upcoming bookings
function upcoming_link(int $staffId): string {
    return 'dashboard.php?' . http_build_query([
        'staff' => $staffId, 'from' => date('Y-m-d'), 'to' => date('Y-m-d', strtotime('+1 year')),
    ]) . '#schedule';
}

// ---------- Handle form submissions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)(filter_input(INPUT_POST, 'staff_id', FILTER_VALIDATE_INT) ?: 0);

    if ($action === 'create' || $action === 'update') {
        $form = read_staff_form($serviceIds, $errors);
        $old  = $action === 'update' ? load_staff($conn, $id) : null;
        if ($action === 'update' && !$old) {
            $errors[] = 'That staff member could not be found.';
        }
        if (!$errors && email_taken($conn, $form['email'], $id)) {
            $errors[] = 'Another staff member already uses that email address.';
        }

        if (!$errors) {
            $conn->begin_transaction();
            try {
                if ($action === 'create') {
                    $stmt = $conn->prepare("INSERT INTO staff (full_name, email, phone, specialty, is_active) VALUES (?, ?, ?, ?, 1)");
                    $stmt->bind_param('ssss', $form['full_name'], $form['email'], $form['phone'], $form['specialty']);
                    $stmt->execute();
                    $id = (int)$conn->insert_id;
                } else {
                    $stmt = $conn->prepare("UPDATE staff SET full_name = ?, email = ?, phone = ?, specialty = ? WHERE staff_id = ?");
                    $stmt->bind_param('ssssi', $form['full_name'], $form['email'], $form['phone'], $form['specialty'], $id);
                    $stmt->execute();
                }
                save_services($conn, $id, $form['services']);
                $conn->commit();

                if ($action === 'create') {
                    $msg = "{$form['full_name']} has been added. Next, add their working hours on the Schedules page so customers can book them.";
                    if (!$form['services']) {
                        $msg .= ' They offer no services yet, so they can\'t be booked until you tick some.';
                    }
                } else {
                    $msg = "{$form['full_name']}'s details have been saved.";
                    // Upcoming bookings for a service they no longer offer
                    $check = $conn->prepare(
                        "SELECT COUNT(*) AS c FROM appointments a
                           LEFT JOIN staff_services ss ON ss.staff_id = a.staff_id AND ss.service_id = a.service_id
                          WHERE a.staff_id = ? AND a.appt_date >= CURDATE()
                            AND a.status IN ('Pending', 'Confirmed') AND ss.staff_id IS NULL"
                    );
                    $check->bind_param('i', $id);
                    $check->execute();
                    if ($n = (int)$check->get_result()->fetch_assoc()['c']) {
                        $msg .= " Note: $n upcoming booking(s) are for a service they no longer offer. They are kept, "
                              . 'and listed under "Needs attention" on the Dashboard so you can keep, move or cancel each one.';
                    }
                }
                set_flash('success', $msg);
                header('Location: staff.php');
                exit;
            } catch (mysqli_sql_exception $e) {
                $conn->rollback();
                error_log('Saving staff failed: ' . $e->getMessage());
                $errors[] = $e->getCode() === 1062
                    ? 'Another staff member already uses that email address.'
                    : 'Sorry, the staff member could not be saved. Nothing was changed.';
            }
        }
        $editStaff = ['staff_id' => $id] + $form; // keep the form filled in after an error
    }

    if ($action === 'deactivate') {
        $staff = load_staff($conn, $id);
        if (!$staff) {
            set_flash('error', 'That staff member could not be found.');
        } elseif ((int)$staff['is_active'] !== 1) {
            set_flash('error', "{$staff['full_name']} is already inactive.");
        } elseif ($n = upcoming_bookings($conn, $id)) {
            // Their customers must be looked after first
            set_flash('error', "{$staff['full_name']} still has $n upcoming booking(s). Move them to another therapist "
                . "or cancel them first (use \"View bookings\" next to their name), then deactivate.");
        } else {
            $conn->begin_transaction();
            try {
                $upd = $conn->prepare("UPDATE staff SET is_active = 0 WHERE staff_id = ?");
                $upd->bind_param('i', $id);
                $upd->execute();
                // Future shifts are no longer needed; past shifts stay for the utilisation report
                $del = $conn->prepare("DELETE FROM schedules WHERE staff_id = ? AND work_date >= CURDATE()");
                $del->bind_param('i', $id);
                $del->execute();
                $removed = $del->affected_rows;
                $conn->commit();
                set_flash('success', "{$staff['full_name']} has been deactivated and can no longer be booked."
                    . ($removed ? " $removed future shift(s) were removed." : '') . ' Their past bookings stay in the reports.');
            } catch (mysqli_sql_exception $e) {
                $conn->rollback();
                error_log('Deactivating staff failed: ' . $e->getMessage());
                set_flash('error', 'Sorry, the staff member could not be deactivated. Nothing was changed.');
            }
        }
        header('Location: staff.php');
        exit;
    }

    if ($action === 'reactivate') {
        $staff = load_staff($conn, $id);
        if (!$staff) {
            set_flash('error', 'That staff member could not be found.');
        } else {
            $upd = $conn->prepare("UPDATE staff SET is_active = 1 WHERE staff_id = ?");
            $upd->bind_param('i', $id);
            $upd->execute();
            set_flash('success', "{$staff['full_name']} is active again. Add their working hours on the Schedules page so customers can book them.");
        }
        header('Location: staff.php');
        exit;
    }
}

// ---------- Staff member being edited (?edit=ID) ----------
if (!isset($editStaff) && ($editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT))) {
    $editStaff = load_staff($conn, $editId);
    if ($editStaff) {
        $stmt = $conn->prepare("SELECT service_id FROM staff_services WHERE staff_id = ?");
        $stmt->bind_param('i', $editId);
        $stmt->execute();
        $editStaff['services'] = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'service_id'));
    } else {
        $errors[] = 'That staff member could not be found.';
    }
}
$form = $editStaff ?? ['staff_id' => 0, 'full_name' => '', 'email' => '', 'phone' => '', 'specialty' => '', 'services' => []];
$isEdit = !empty($form['staff_id']);

// ---------- Staff list (active first), 20 per page ----------
$total = (int)$conn->query("SELECT COUNT(*) AS c FROM staff")->fetch_assoc()['c'];
$pg = paginate($total);
$list = $conn->prepare(
    "SELECT s.staff_id, s.full_name, s.email, s.phone, s.specialty, s.is_active,
            (SELECT GROUP_CONCAT(sv.name ORDER BY sv.name SEPARATOR ', ')
               FROM staff_services ss JOIN services sv ON sv.service_id = ss.service_id
              WHERE ss.staff_id = s.staff_id) AS offers,
            (SELECT COUNT(*) FROM appointments a
              WHERE a.staff_id = s.staff_id AND a.appt_date >= CURDATE()
                AND a.status IN ('Pending', 'Confirmed')) AS upcoming
       FROM staff s
      ORDER BY s.is_active DESC, s.full_name
      LIMIT ? OFFSET ?"
);
$list->bind_param('ii', $pg['per_page'], $pg['offset']);
$list->execute();
$staffRows = $list->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Staff - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container wide">
    <h1>Staff</h1>
    <p class="muted">Add new therapists, update their details and services, and deactivate staff who have left. Deactivated staff can't be booked, but their past bookings stay in the reports.</p>

    <?php show_flash(); ?>
    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <h2 id="staff-form"><?= $isEdit ? 'Edit ' . e($form['full_name']) : 'Add a staff member' ?></h2>
    <form method="post" id="staffForm" novalidate>
        <input type="hidden" name="action" value="<?= $isEdit ? 'update' : 'create' ?>">
        <?php if ($isEdit): ?><input type="hidden" name="staff_id" value="<?= (int)$form['staff_id'] ?>"><?php endif; ?>
        <div class="toolbar">
            <label>Full name <input name="full_name" id="s_name" value="<?= e($form['full_name']) ?>" maxlength="100" required></label>
            <label>Work email <input type="email" name="email" id="s_email" value="<?= e($form['email']) ?>" maxlength="120" required></label>
            <label>Phone <input type="tel" name="phone" id="s_phone" value="<?= e($form['phone']) ?>" maxlength="20" required></label>
            <label>Specialty <input name="specialty" value="<?= e((string)$form['specialty']) ?>" maxlength="100" placeholder="e.g. Facials & Skincare"></label>
        </div>
        <fieldset class="checkbox-list">
            <legend>Services they offer</legend>
            <?php foreach ($services as $svc): ?>
                <label>
                    <input type="checkbox" name="services[]" value="<?= (int)$svc['service_id'] ?>"
                           <?= in_array((int)$svc['service_id'], $form['services'], true) ? 'checked' : '' ?>>
                    <?= e($svc['name']) ?>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <button class="btn"><?= $isEdit ? 'Save changes' : 'Add staff member' ?></button>
        <?php if ($isEdit): ?><a class="btn secondary" href="staff.php">Cancel</a><?php endif; ?>
    </form>

    <h2 id="staff-list" class="section-gap">All staff</h2>
    <div class="table-scroll">
    <table>
        <thead>
            <tr><th>Name</th><th>Contact</th><th>Specialty</th><th>Offers</th><th>Upcoming</th><th>Status</th><th class="no-print">Actions</th></tr>
        </thead>
        <tbody>
        <?php foreach ($staffRows as $s): $active = (int)$s['is_active'] === 1; ?>
            <tr class="<?= $active ? '' : 'row-inactive' ?>">
                <td><strong><?= e($s['full_name']) ?></strong></td>
                <td><?= e($s['email']) ?><br><small class="muted"><?= e($s['phone']) ?></small></td>
                <td><?= e((string)($s['specialty'] ?? '')) ?></td>
                <td><small><?= e((string)($s['offers'] ?? '')) ?: '<span class="muted">None. Can\'t be booked.</span>' ?></small></td>
                <td>
                    <?= (int)$s['upcoming'] ?>
                    <?php if ((int)$s['upcoming'] > 0): ?>
                        <br><a href="<?= e(upcoming_link((int)$s['staff_id'])) ?>"><small>View bookings</small></a>
                    <?php endif; ?>
                </td>
                <td><span class="badge <?= $active ? 'account-active' : 'account-inactive' ?>"><?= $active ? 'Active' : 'Inactive' ?></span></td>
                <td class="actions no-print">
                    <a class="btn small secondary" href="staff.php?edit=<?= (int)$s['staff_id'] ?>#staff-form">Edit</a>
                    <form method="post" class="js-confirm"
                          data-confirm="<?= e($active
                              ? "Deactivate {$s['full_name']}? They will no longer be bookable and their future shifts will be removed."
                              : "Reactivate {$s['full_name']}?") ?>">
                        <input type="hidden" name="action" value="<?= $active ? 'deactivate' : 'reactivate' ?>">
                        <input type="hidden" name="staff_id" value="<?= (int)$s['staff_id'] ?>">
                        <button class="btn small <?= $active ? 'danger' : '' ?>"><?= $active ? 'Deactivate' : 'Reactivate' ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php pagination_bar($pg, 'staff-list'); ?>
</main>

<script>
// Ask before deactivating or reactivating
document.querySelectorAll('form.js-confirm').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (!confirm(form.dataset.confirm)) e.preventDefault();
    });
});

// Client-side checks for the staff form (the server checks everything again)
document.getElementById('staffForm').addEventListener('submit', function (e) {
    const errors = [];
    if (document.getElementById('s_name').value.trim() === '') errors.push('Please enter the staff member\'s full name.');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(document.getElementById('s_email').value.trim())) errors.push('Please enter a valid work email address.');
    if (!/^[0-9+\s-]{7,20}$/.test(document.getElementById('s_phone').value.trim())) errors.push('Please enter a valid phone number.');
    if (errors.length) {
        e.preventDefault();
        alert(errors.join('\n'));
        return;
    }
    if (!this.querySelector('input[name="services[]"]:checked')
        && !confirm('No services are ticked, so customers won\'t be able to book this person. Save anyway?')) {
        e.preventDefault();
    }
});
</script>
</body>
</html>
