<?php
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE) session_start();

// South African time for "today", booking times and reset-link expiry
date_default_timezone_set('Africa/Johannesburg');

// Web path to the project folder, e.g. "/GlowWell%20Beauty/". The ONLY place it is defined.
// It is worked out from where the project sits on disk, so links keep working if the
// folder is renamed or moved (Apache or `php -S`). Falls back to the usual folder name.
function detect_base_url(): string {
    $fallback = '/GlowWell%20Beauty/';
    $root   = realpath(__DIR__ . '/..');                        // project folder on disk
    $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');      // page being run, on disk
    $url    = $_SERVER['SCRIPT_NAME'] ?? '';                    // same page, as a URL path
    if (!$root || !$script || $url === '' || stripos($script, $root) !== 0) {
        return $fallback;
    }
    // The page's path inside the project, e.g. "/api/availability.php"
    $inside = str_replace('\\', '/', substr($script, strlen($root)));
    if (strcasecmp(substr($url, -strlen($inside)), $inside) !== 0) {
        return $fallback;
    }
    // What's left of the URL is the project folder, e.g. "/GlowWell Beauty" -> "/GlowWell%20Beauty/"
    $base = substr($url, 0, -strlen($inside));
    return rtrim(implode('/', array_map('rawurlencode', explode('/', $base))), '/') . '/';
}
define('BASE_URL', detect_base_url());

$DB_HOST = 'localhost';
$DB_USER = 'your_database_username';
$DB_PASS = 'your_database_password';
$DB_NAME = 'your_database_name';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    // Never expose raw DB errors to end users
    error_log($e->getMessage());
    die('<p class="error">Sorry, the system is temporarily unavailable.</p>');
}

// If the admin deactivates an account while that person is logged in,
// they are logged out on their next page load (every page loads this file).
if (!empty($_SESSION['user_id'])) {
    $activeCheck = $conn->prepare("SELECT is_active FROM users WHERE user_id = ?");
    $sessionUser = (int)$_SESSION['user_id'];
    $activeCheck->bind_param('i', $sessionUser);
    $activeCheck->execute();
    $account = $activeCheck->get_result()->fetch_assoc();
    if (!$account || (int)$account['is_active'] !== 1) {
        $_SESSION = [];   // end the session; pages that need a login will send them to login.php
        session_regenerate_id(true);
    }
}
?>