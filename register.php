<?php
// register.php
require_once 'config/db.php';
$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full  = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $pass  = $_POST['password'] ?? '';

    if (empty($full))  $errors[] = 'Full name is required.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required.';
    if (empty($phone) || !preg_match('/^[0-9+\s-]{7,20}$/', $phone)) $errors[] = 'Valid phone is required.';
    if (strlen($pass) < 8) $errors[] = 'Password must be at least 8 characters.';

    if (!$errors) {
        // duplicate check with prepared statement
        $chk = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
        $chk->bind_param('s', $email); $chk->execute();
        if ($chk->get_result()->num_rows > 0) {
            $errors[] = 'This email is already registered.';
        } else {
            $hash = password_hash($pass, PASSWORD_DEFAULT);
            $ins = $conn->prepare(
              "INSERT INTO users (full_name,email,phone,password_hash,role)
               VALUES (?,?,?,?,'customer')");
            $ins->bind_param('ssss', $full, $email, $phone, $hash);
            $ins->execute();
            $success = 'Account created! You can now log in.';
        }
    }
}
?>
<!DOCTYPE html><html><head><meta charset="utf-8"><title>Register</title>
<link rel="stylesheet" href="assets/css/style.css"></head><body>
<?php include 'includes/header.php'; ?>
<section class="card">
  <h2>Create your account</h2>
  <?php foreach ($errors as $er): ?><p class="error"><?= htmlspecialchars($er) ?></p><?php endforeach; ?>
  <?php if ($success): ?><p class="success"><?= htmlspecialchars($success) ?></p><?php endif; ?>
  <form method="post" id="regForm" novalidate>
    <?php // Keep what was typed if the server finds a problem (never the password) ?>
    <label>Full name <input name="full_name" id="r_name" value="<?= $errors ? htmlspecialchars($full) : '' ?>" required></label>
    <label>Email <input type="email" name="email" id="r_email" value="<?= $errors ? htmlspecialchars($email) : '' ?>" required></label>
    <label>Phone <input type="tel" name="phone" id="r_phone" value="<?= $errors ? htmlspecialchars($phone) : '' ?>" required></label>
    <label>Password <input type="password" name="password" id="r_pass" minlength="8" required></label>
    <button class="btn">Register</button>
  </form>
  <p class="form-footer">Already have an account? <a href="login.php">Log in</a></p>
</section>
<script src="assets/js/validate.js"></script></body></html>