<?php
// login.php
require_once 'config/db.php';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $pass  = $_POST['password'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || empty($pass)) {
        $error = 'Please enter a valid email and password.';
    } else {
        $stmt = $conn->prepare("SELECT user_id,full_name,password_hash,role,is_active FROM users WHERE email = ?");
        $stmt->bind_param('s', $email); $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();

        if (!$u || !password_verify($pass, $u['password_hash'])) {
            $error = 'Invalid email or password.';
        } elseif ((int)$u['is_active'] !== 1) {
            // Only said after a correct password, so this can't be used to probe which accounts exist
            $error = 'This account has been deactivated. Please contact GlowWell if you think this is a mistake.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id']   = $u['user_id'];
            $_SESSION['full_name'] = $u['full_name'];
            $_SESSION['role']      = $u['role'];
            header('Location: ' . ($u['role'] === 'admin' ? 'dashboard.php' : 'my-bookings.php'));
            exit;
        }
    }
}
?>
<!DOCTYPE html><html><head><meta charset="utf-8"><title>Login</title>
<link rel="stylesheet" href="assets/css/style.css"></head><body>
<?php include 'includes/header.php'; ?>
<section class="card">
  <h2>Login</h2>
  <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <form method="post">
    <label>Email <input type="email" name="email" required></label>
    <label>Password <input type="password" name="password" required></label>
    <button class="btn">Login</button>
  </form>
  <p class="form-footer"><a href="forgot-password.php">Forgot your password?</a> · <a href="register.php">Create an account</a></p>
</section>
</body></html>