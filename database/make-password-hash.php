<?php

// Creates a password hash for the administrator account.
//
// Run on your own computer (not on the server), for example in PowerShell:
//   C:\xampp\php\php.exe database\make-password-hash.php
//
// Type a test-only password of 15-72 characters. Copy the line that starts
// with $2y$ into the ADMIN_PASSWORD_HASH environment property.
// The password itself is never stored or printed again.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

fwrite(STDERR, 'Type the administrator password (15-72 characters): ');
$password = rtrim((string) fgets(STDIN), "\r\n");

if (strlen($password) < 15 || strlen($password) > 72) {
    fwrite(STDERR, "The password must be between 15 and 72 characters.\n");
    exit(1);
}

fwrite(STDOUT, password_hash($password, PASSWORD_DEFAULT) . "\n");
