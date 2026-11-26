<?php

// Database connection.
//
// On AWS Elastic Beanstalk, set these environment properties:
//   DB_HOST, DB_PORT (optional, default 3306), DB_NAME (optional,
//   default paper_trail_books), DB_USER and DB_PASSWORD.
//
// If DB_HOST is not set, the local config.local.php file is used instead
// (local XAMPP development). Credentials are never stored in this file.

$readSetting = static function (string $name): ?string {
    $value = $_SERVER[$name] ?? getenv($name);

    return is_string($value) && $value !== '' ? $value : null;
};

if ($readSetting('DB_HOST') !== null) {
    $config = [
        'host' => $readSetting('DB_HOST'),
        'port' => (int) ($readSetting('DB_PORT') ?? 3306),
        'database' => $readSetting('DB_NAME') ?? 'paper_trail_books',
        'username' => (string) $readSetting('DB_USER'),
        'password' => (string) $readSetting('DB_PASSWORD'),
    ];
} else {
    $config = require __DIR__ . '/config.local.php';
}

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
    $config['host'],
    $config['port'],
    $config['database']
);

$pdo = new PDO(
    $dsn,
    $config['username'],
    $config['password'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

unset($config, $readSetting);
