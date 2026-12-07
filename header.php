<?php 
// config/db.php starts the session and defines BASE_URL. Pages normally load it first;
// require_once makes sure it is there without loading it twice.
require_once __DIR__ . '/../config/db.php';
?>
<header class="site-header">
  <a href="<?= BASE_URL ?>index.php" class="logo">GlowWell</a>
  <nav>
    <?php if (!empty($_SESSION['user_id'])): ?>
      <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
        <a href="<?= BASE_URL ?>dashboard.php">Dashboard</a>
        <a href="<?= BASE_URL ?>staff.php">Staff</a>
        <a href="<?= BASE_URL ?>schedules.php">Schedules</a>
        <a href="<?= BASE_URL ?>staff-services.php">Staff Services</a>
        <a href="<?= BASE_URL ?>reports.php">Reports</a>
        <a href="<?= BASE_URL ?>customers.php">Customers</a>
      <?php else: ?>
        <a href="<?= BASE_URL ?>index.php#booking">Book Appointment</a>
        <a href="<?= BASE_URL ?>portal.php">My Portal</a>
        <a href="<?= BASE_URL ?>my-bookings.php">My Bookings</a>
		<a href="<?= BASE_URL ?>my-reports.php">My Reports</a>
        <a href="<?= BASE_URL ?>profile.php">My Profile</a>
        <a href="<?= BASE_URL ?>contact.php">Contact Us</a>
      <?php endif; ?>
      <span class="user">Hi, <?= htmlspecialchars($_SESSION['full_name'] ?? 'User') ?></span>
      <a href="<?= BASE_URL ?>logout.php">Logout</a>
    <?php else: ?>
      <a href="<?= BASE_URL ?>index.php">Home</a>
      <a href="<?= BASE_URL ?>contact.php">Contact Us</a>
      <a href="<?= BASE_URL ?>login.php">Login</a>
      <a href="<?= BASE_URL ?>register.php">Register</a>
    <?php endif; ?>
  </nav>
</header>