<?php
// customers.php — admin: list registered customers and deactivate / reactivate their accounts.
// Accounts are deactivated rather than deleted, so past visits stay in the revenue reports.
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/pagination.php';
require_admin(); // Ensures only admin can see this

// Back to the same page of the list after an action
$self = 'customers.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');

// ---------- Deactivate / reactivate ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)(filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT) ?: 0);

    // Only customer accounts can be changed here (never the admin)
    $find = $conn->prepare("SELECT full_name, is_active FROM users WHERE user_id = ? AND role = 'customer'");
    $find->bind_param('i', $id);
    $find->execute();
    $customer = $find->get_result()->fetch_assoc();

    if (!$customer) {
        set_flash('error', 'That customer could not be found.');
    } elseif ($action === 'deactivate' && (int)$customer['is_active'] === 1) {
        $conn->begin_transaction();
        try {
            $upd = $conn->prepare("UPDATE users SET is_active = 0 WHERE user_id = ?");
            $upd->bind_param('i', $id);
            $upd->execute();

            // Free their upcoming slots for other customers
            $cancel = $conn->prepare(
                "UPDATE appointments SET status = 'Cancelled'
                  WHERE user_id = ? AND appt_date >= CURDATE() AND status IN ('Pending', 'Confirmed')"
            );
            $cancel->bind_param('i', $id);
            $cancel->execute();
            $cancelled = $cancel->affected_rows;

            // Open password-reset links must not work for a closed account
            $resets = $conn->prepare("DELETE FROM password_resets WHERE user_id = ?");
            $resets->bind_param('i', $id);
            $resets->execute();

            $conn->commit();
            set_flash('success', "{$customer['full_name']}'s account has been deactivated. They can no longer log in."
                . ($cancelled ? " $cancelled upcoming booking(s) were cancelled." : '')
                . ' Their past visits stay in the reports.');
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            error_log('Deactivating customer failed: ' . $e->getMessage());
            set_flash('error', 'Sorry, the account could not be deactivated. Nothing was changed.');
        }
    } elseif ($action === 'reactivate' && (int)$customer['is_active'] !== 1) {
        $upd = $conn->prepare("UPDATE users SET is_active = 1 WHERE user_id = ?");
        $upd->bind_param('i', $id);
        $upd->execute();
        set_flash('success', "{$customer['full_name']}'s account is active again and they can log in. "
            . 'Bookings that were cancelled when the account was deactivated are not restored.');
    } else {
        set_flash('error', 'Nothing was changed: the account is already ' . ((int)$customer['is_active'] === 1 ? 'active.' : 'inactive.'));
    }
    header('Location: ' . $self);
    exit;
}

// ---------- Customer list, 20 per page ----------
$total = (int)$conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'customer'")->fetch_assoc()['c'];
$pg = paginate($total);

$stmt = $conn->prepare(
    "SELECT u.user_id, u.full_name, u.email, u.phone, u.created_at, u.is_active,
            (SELECT COUNT(*) FROM appointments a
              WHERE a.user_id = u.user_id AND a.appt_date >= CURDATE()
                AND a.status IN ('Pending', 'Confirmed')) AS upcoming
       FROM users u
      WHERE u.role = 'customer'
      ORDER BY u.user_id DESC
      LIMIT ? OFFSET ?"
);
$stmt->bind_param('ii', $pg['per_page'], $pg['offset']);
$stmt->execute();
$customers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Customers - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container wide">
    <h2 id="customer-list">Registered Customers</h2>
    <p class="muted">All registered customers. Deactivating an account stops the customer from logging in and cancels their upcoming bookings; their past visits stay in the reports.</p>

    <?php show_flash(); ?>

    <div class="table-scroll">
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Full Name</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Joined Date</th>
                <th>Upcoming</th>
                <th>Status</th>
                <th class="no-print">Action</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($customers): ?>
                <?php foreach ($customers as $row): $active = (int)$row['is_active'] === 1; $upcoming = (int)$row['upcoming']; ?>
                    <tr class="<?= $active ? '' : 'row-inactive' ?>">
                        <td>#<?= (int)$row['user_id'] ?></td>
                        <td><strong><?= e($row['full_name']) ?></strong></td>
                        <td><?= e($row['email']) ?></td>
                        <td><?= e($row['phone']) ?></td>
                        <td><?= !empty($row['created_at']) ? date('M d, Y', strtotime($row['created_at'])) : 'N/A' ?></td>
                        <td><?= $upcoming ?></td>
                        <td><span class="badge <?= $active ? 'account-active' : 'account-inactive' ?>"><?= $active ? 'Active' : 'Inactive' ?></span></td>
                        <td class="no-print">
                            <form method="post" action="<?= e($self) ?>" class="js-confirm"
                                  data-confirm="<?= e($active
                                      ? "Deactivate {$row['full_name']}'s account? They won't be able to log in"
                                        . ($upcoming ? " and their $upcoming upcoming booking(s) will be cancelled." : '.')
                                      : "Reactivate {$row['full_name']}'s account?") ?>">
                                <input type="hidden" name="action" value="<?= $active ? 'deactivate' : 'reactivate' ?>">
                                <input type="hidden" name="user_id" value="<?= (int)$row['user_id'] ?>">
                                <button class="btn small <?= $active ? 'danger' : '' ?>"><?= $active ? 'Deactivate' : 'Reactivate' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="8" class="empty-row">No customers found.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php pagination_bar($pg, 'customer-list'); ?>
</main>

<script>
// Ask before deactivating or reactivating an account
document.querySelectorAll('form.js-confirm').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (!confirm(form.dataset.confirm)) e.preventDefault();
    });
});
</script>
</body>
</html>
