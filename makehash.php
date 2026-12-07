<?php
header('Content-Type: text/plain; charset=utf-8');

$passwords = [
    'Password123',
];

foreach ($passwords as $p) {
    echo "Password: $p\n";
    echo "Hash:     " . password_hash($p, PASSWORD_DEFAULT) . "\n\n";
}