<?php
// includes/mailer.php
// Sends a plain-text email and keeps a copy in api/last_email_sent.txt,
// because a local server (AMPPS / php -S) usually can't deliver real email.
// The copy lets you demonstrate notifications in the user guide.

function send_notification(string $to, string $subject, string $body): void {
    $headers  = "From: no-reply@glowwell.co.za\r\n";
    $headers .= "Reply-To: support@glowwell.co.za\r\n";

    try {
        @mail($to, $subject, $body, $headers); // suppress warnings when no mail server is set up
        @file_put_contents(__DIR__ . '/../api/last_email_sent.txt', "TO: $to\nSUBJECT: $subject\n\n$body");
    } catch (Throwable $e) {
        // A failed email must never break the page that sent it
        error_log('Email failed: ' . $e->getMessage());
    }
}

// Absolute URL to a page in this project, e.g. app_url('reset-password.php?token=...').
// Works on Apache (port 80) and on the PHP built-in server (port 8000).
function app_url(string $page): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost'; // includes the port, e.g. localhost:8000
    return "$scheme://$host" . BASE_URL . $page;   // BASE_URL comes from config/db.php
}
