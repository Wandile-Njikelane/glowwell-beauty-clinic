<?php
// reset-password.php — the customer arrives here from forgot-password.php after their email and
// phone number matched, and chooses a new password. The one-time token in the address
// expires after 1 hour and can only be used once.
require_once __DIR__ . '/config/db.php';

$token = $_GET['token'] ?? $_POST['token'] ?? '';
$error = '';
$done  = false;

// Finds the reset request for this token, or returns null if it is invalid, used or expired
function find_reset(mysqli $conn, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $hash = hash('sha256', $token);
    $stmt = $conn->prepare("SELECT reset_id, user_id, expires_at, used_at FROM password_resets WHERE token_hash = ?");
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $reset = $stmt->get_result()->fetch_assoc();
    if (!$reset || $reset['used_at'] !== null || strtotime($reset['expires_at']) < time()) {
        return null;
    }
    return $reset;
}

$reset = find_reset($conn, $token);

if ($reset && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass    = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';

    if ($pass === '' || $confirm === '') {
        $error = 'Please fill in both password fields.';
    } elseif (strlen($pass) < 8) {
        $error = 'Your new password must be at least 8 characters.';
    } elseif ($pass !== $confirm) {
        $error = 'The two passwords do not match.';
    } else {
        $userId  = (int)$reset['user_id'];
        $resetId = (int)$reset['reset_id'];
        $hash    = password_hash($pass, PASSWORD_DEFAULT);

        $conn->begin_transaction();
        try {
            $upd = $conn->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
            $upd->bind_param('si', $hash, $userId);
            $upd->execute();

            // Use up this link and remove any other open links for the account
            $used = $conn->prepare("UPDATE password_resets SET used_at = NOW() WHERE reset_id = ?");
            $used->bind_param('i', $resetId);
            $used->execute();
            $clean = $conn->prepare("DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL");
            $clean->bind_param('i', $userId);
            $clean->execute();

            $conn->commit();
            $done = true;
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            error_log('Password reset failed: ' . $e->getMessage());
            $error = 'Sorry, your password could not be changed. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Reset Password - GlowWell</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<?php include 'includes/header.php'; ?>
<section class="card">
  <h2>Choose a new password</h2>

  <?php if ($done): ?>
    <p class="success">Your password has been changed. You can now log in with your new password.</p>
    <a class="btn" href="login.php">Go to login</a>

  <?php elseif (!$reset): ?>
    <p class="error">This password reset has expired or was already used. Please start again.</p>
    <a class="btn" href="forgot-password.php">Start again</a>

  <?php else: ?>
    <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <form method="post" id="resetForm" novalidate>
      <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
      <label>New password <input type="password" name="password" id="p1" minlength="8" required></label>
      <label>Confirm new password <input type="password" name="confirm" id="p2" minlength="8" required></label>
      <p class="muted" id="pwHint">At least 8 characters.</p>
      <button class="btn">Save new password</button>
    </form>
    <script>
    // Live feedback while typing, and a final check before sending
    (function () {
        const p1 = document.getElementById('p1'), p2 = document.getElementById('p2'), hint = document.getElementById('pwHint');
        function check() {
            if (p1.value.length > 0 && p1.value.length < 8) { hint.textContent = 'At least 8 characters.'; return false; }
            if (p2.value && p1.value !== p2.value)          { hint.textContent = 'The passwords do not match yet.'; return false; }
            hint.textContent = p1.value ? 'Looks good.' : 'At least 8 characters.';
            return p1.value.length >= 8 && p1.value === p2.value;
        }
        p1.addEventListener('input', check);
        p2.addEventListener('input', check);
        document.getElementById('resetForm').addEventListener('submit', function (e) {
            if (!check()) { e.preventDefault(); alert('Please fix the password fields first.'); }
        });
    })();
    </script>
  <?php endif; ?>
</section>
</body>
</html>
