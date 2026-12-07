<?php
// forgot-password.php — a customer proves who they are with the email AND the phone number on
// their account, then goes straight to "Choose a new password" (no email needed).
// Useful for new customers whose account was created automatically by a booking.
require_once __DIR__ . '/config/db.php';

const RESET_VALID_SECONDS = 3600;   // the reset page works for 1 hour, once
const MAX_FAILED_ATTEMPTS = 5;      // wrong email/phone combinations allowed...
const LOCK_SECONDS        = 900;    // ...per 15 minutes, to stop phone numbers being guessed

// Phone numbers compared by digits only, with +27 treated like a leading 0:
// "082 123 4567", "082-123-4567" and "+27 82 123 4567" are the same number.
function normalise_phone(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) === 11 && strpos($digits, '27') === 0) {
        $digits = '0' . substr($digits, 2);
    }
    return $digits;
}

// Failed attempts in this browser session within the last 15 minutes
$_SESSION['reset_fails'] = array_values(array_filter($_SESSION['reset_fails'] ?? [], function ($t) {
    return $t > time() - LOCK_SECONDS;
}));
$locked = count($_SESSION['reset_fails']) >= MAX_FAILED_ATTEMPTS;

$error = '';
$email = '';
$phone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');

    if ($locked) {
        $error = 'Too many attempts. Please wait 15 minutes and try again, or contact the clinic.';
    } elseif ($email === '' || $phone === '') {
        $error = 'Please enter both your email address and your phone number.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'That email address does not look valid.';
    } else {
        try {
            // Only active customer accounts can be reset here (never the admin)
            $stmt = $conn->prepare(
                "SELECT user_id, phone FROM users WHERE email = ? AND role = 'customer' AND is_active = 1"
            );
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();

            if ($user && hash_equals(normalise_phone($user['phone']), normalise_phone($phone))) {
                $userId = (int)$user['user_id'];

                // Only the newest reset should work
                $del = $conn->prepare("DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL");
                $del->bind_param('i', $userId);
                $del->execute();

                // One-time token for the reset page; the database only keeps its hash
                $token     = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $token);
                $expires   = date('Y-m-d H:i:s', time() + RESET_VALID_SECONDS);
                $ins = $conn->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)");
                $ins->bind_param('iss', $userId, $tokenHash, $expires);
                $ins->execute();

                $_SESSION['reset_fails'] = [];
                header('Location: reset-password.php?token=' . $token);
                exit;
            }

            // Same message whatever was wrong, so this page can't be used to find out who has an account
            $_SESSION['reset_fails'][] = time();
            $error = 'We couldn\'t match those details. Check the email address and phone number on your account, '
                   . 'or contact the clinic.';
        } catch (mysqli_sql_exception $e) {
            error_log('Password reset request failed: ' . $e->getMessage());
            $error = 'Sorry, we could not process your request right now. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Forgot Password - GlowWell</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<?php include 'includes/header.php'; ?>
<section class="card">
  <h2>Forgot your password?</h2>
  <p class="muted">Enter the email address and phone number on your GlowWell account (the ones you booked or registered with). If they match, you can choose a new password straight away.</p>

  <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>

  <form method="post" id="forgotForm" novalidate>
    <label>Email <input type="email" name="email" id="f_email" value="<?= htmlspecialchars($email) ?>" required></label>
    <label>Phone number <input type="tel" name="phone" id="f_phone" value="<?= htmlspecialchars($phone) ?>" placeholder="e.g. 082 123 4567" required></label>
    <button class="btn">Continue</button>
  </form>
  <p class="form-footer"><a href="login.php">Back to login</a> · Can't remember your phone number? <a href="contact.php">Contact us</a></p>
</section>

<script>
// Quick checks before sending (the server checks again)
document.getElementById('forgotForm').addEventListener('submit', function (e) {
    const errors = [];
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(document.getElementById('f_email').value.trim())) errors.push('Please enter a valid email address.');
    if (!/^[0-9+\s-]{7,20}$/.test(document.getElementById('f_phone').value.trim())) errors.push('Please enter the phone number on your account.');
    if (errors.length) {
        e.preventDefault();
        alert(errors.join('\n'));
    }
});
</script>
</body>
</html>
