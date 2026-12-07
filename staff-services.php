<?php
// staff-services.php — admin: choose which services each therapist offers.
// The booking form only lists therapists who offer the chosen service,
// and the booking API rejects any other combination.
require_once __DIR__ . '/includes/auth.php';
require_admin();

$errors = [];

$staffList = $conn->query("SELECT staff_id, full_name, specialty FROM staff WHERE is_active = 1 ORDER BY full_name")
                  ->fetch_all(MYSQLI_ASSOC);
$services  = $conn->query("SELECT service_id, name, category FROM services ORDER BY category, name")
                  ->fetch_all(MYSQLI_ASSOC);
$staffIds   = array_map('intval', array_column($staffList, 'staff_id'));
$serviceIds = array_map('intval', array_column($services, 'service_id'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Form sends offers[staff_id][] = service_id for every ticked box
    $offers = $_POST['offers'] ?? [];
    if (!is_array($offers)) {
        $offers = [];
    }

    // Keep only real staff/service IDs
    $pairs = [];
    foreach ($offers as $staffId => $ticked) {
        $staffId = (int)$staffId;
        if (!in_array($staffId, $staffIds, true) || !is_array($ticked)) {
            continue;
        }
        foreach ($ticked as $serviceId) {
            $serviceId = (int)$serviceId;
            if (in_array($serviceId, $serviceIds, true)) {
                $pairs[] = [$staffId, $serviceId];
            }
        }
    }

    // Replace each active therapist's services in one transaction
    $conn->begin_transaction();
    try {
        $del = $conn->prepare("DELETE FROM staff_services WHERE staff_id = ?");
        foreach ($staffIds as $staffId) {
            $del->bind_param('i', $staffId);
            $del->execute();
        }
        $ins = $conn->prepare("INSERT INTO staff_services (staff_id, service_id) VALUES (?, ?)");
        foreach ($pairs as [$staffId, $serviceId]) {
            $ins->bind_param('ii', $staffId, $serviceId);
            $ins->execute();
        }
        $conn->commit();

        $msg = 'Staff services saved.';

        // Warn about services nobody can perform any more
        $offered = array_unique(array_column($pairs, 1));
        $orphans = [];
        foreach ($services as $svc) {
            if (!in_array((int)$svc['service_id'], $offered, true)) {
                $orphans[] = $svc['name'];
            }
        }
        if ($orphans) {
            $msg .= ' Note: no therapist offers ' . implode(', ', $orphans) . ', so customers cannot book it.';
        }

        // Warn about upcoming bookings that no longer match
        $mismatch = (int)$conn->query(
            "SELECT COUNT(*) AS c
               FROM appointments a
               LEFT JOIN staff_services ss ON ss.staff_id = a.staff_id AND ss.service_id = a.service_id
              WHERE a.status IN ('Pending', 'Confirmed')
                AND a.appt_date >= CURDATE()
                AND ss.staff_id IS NULL"
        )->fetch_assoc()['c'];
        if ($mismatch) {
            $msg .= " $mismatch upcoming booking(s) are with a therapist who no longer offers that service. They are kept, "
                  . 'and listed under "Needs attention" on the Dashboard so you can keep, move or cancel each one.';
        }

        set_flash('success', $msg);
        header('Location: staff-services.php');
        exit;
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        error_log('Saving staff services failed: ' . $e->getMessage());
        $errors[] = 'Sorry, the changes could not be saved. Nothing was changed.';
    }
}

// Current links as "staffId-serviceId" for quick lookup
$current = [];
foreach ($conn->query("SELECT staff_id, service_id FROM staff_services")->fetch_all(MYSQLI_ASSOC) as $row) {
    $current[$row['staff_id'] . '-' . $row['service_id']] = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Staff Services - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Staff Services</h1>
    <p class="muted">Tick the services each therapist is qualified to perform. Customers will only be able to book a therapist for the services ticked here.</p>

    <?php show_flash(); ?>
    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <form method="post">
        <div class="table-scroll">
        <table class="matrix">
            <thead>
                <tr>
                    <th>Therapist</th>
                    <?php foreach ($services as $svc): ?>
                        <th><?= e($svc['name']) ?><br><small><?= e($svc['category']) ?></small></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($staffList as $st): ?>
                <tr>
                    <td>
                        <strong><?= e($st['full_name']) ?></strong><br>
                        <small class="muted"><?= e((string)($st['specialty'] ?? '')) ?></small>
                    </td>
                    <?php foreach ($services as $svc): ?>
                        <?php $key = $st['staff_id'] . '-' . $svc['service_id']; ?>
                        <td>
                            <input type="checkbox"
                                   name="offers[<?= (int)$st['staff_id'] ?>][]"
                                   value="<?= (int)$svc['service_id'] ?>"
                                   aria-label="<?= e($st['full_name'] . ' offers ' . $svc['name']) ?>"
                                   <?= isset($current[$key]) ? 'checked' : '' ?>>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <button class="btn">Save changes</button>
    </form>
</main>
</body>
</html>
