<?php
require_once __DIR__ . '/../config/db.php'; // also defines BASE_URL

function require_login(): void {
    if (empty($_SESSION['user_id'])) {
        header('Location: ' . BASE_URL . 'login.php'); exit;
    }
}
function require_admin(): void {
    require_login();
    if (($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        die('Access denied.');
    }
}
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

// One-time messages shown on the next page after a redirect
function set_flash(string $type, string $text): void {
    $_SESSION['flash'] = ['type' => $type, 'text' => $text];
}
function show_flash(): void {
    if (empty($_SESSION['flash'])) return;
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    echo '<p class="' . ($flash['type'] === 'success' ? 'success' : 'error') . '">' . e($flash['text']) . '</p>';
}
?>