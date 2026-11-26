<?php

// Command-line database setup for the AWS deployment.
//
// Run automatically by .platform/hooks/postdeploy/01_setup_database.sh after each
// deployment, or manually:  php database/setup.php
//
// Safe to run more than once:
// - a table is only created (and the sample books only inserted) when the table
//   does not exist yet, so existing data is never overwritten;
// - the application database account and the optional administrator are
//   created if missing.
//
// Settings come from environment variables (never from files in this project):
//   DB_HOST, DB_PORT (default 3306), DB_NAME (default paper_trail_books)
//   SETUP_DB_USER, SETUP_DB_PASSWORD   Setup account that may create tables and
//                                      users (the RDS master user). If SETUP_DB_USER
//                                      is not set, setup is skipped.
//   DB_USER, DB_PASSWORD               Limited account the web application uses.
//                                      Created here if it does not exist.
//   ADMIN_EMAIL, ADMIN_PASSWORD         Optional. Creates (or promotes) this
//                                      administrator. Use a test-only password of
//                                      15-72 characters and remove ADMIN_PASSWORD
//                                      from the environment after the first run.
//                                      (ADMIN_PASSWORD_HASH may be used instead of
//                                      ADMIN_PASSWORD; see make-password-hash.php.)

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function setupEnv(string $name): ?string
{
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : null;
}

function setupLog(string $message): void
{
    echo '[setup] ' . $message . PHP_EOL;
}

// Splits an SQL dump into statements (full-line comments removed).
function setupStatements(string $file): array
{
    $lines = [];

    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $trimmed = trim($line);

        if ($trimmed === '' || strpos($trimmed, '--') === 0) {
            continue;
        }

        $lines[] = $line;
    }

    $statements = [];
    $current = '';

    foreach ($lines as $line) {
        $current .= $line . "\n";

        if (substr(rtrim($line), -1) === ';') {
            $statements[] = $current;
            $current = '';
        }
    }

    if (trim($current) !== '') {
        $statements[] = $current;
    }

    return $statements;
}

function setupTableExists(PDO $pdo, string $database, string $table): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = :db AND table_name = :t'
    );
    $statement->execute(['db' => $database, 't' => $table]);

    return (int) $statement->fetchColumn() > 0;
}

$setupUser = setupEnv('SETUP_DB_USER');

if ($setupUser === null) {
    setupLog('SETUP_DB_USER is not set: database setup skipped.');
    exit(0);
}

$host = setupEnv('DB_HOST');
$port = (int) (setupEnv('DB_PORT') ?? 3306);
$database = setupEnv('DB_NAME') ?? 'paper_trail_books';
$setupPassword = setupEnv('SETUP_DB_PASSWORD') ?? '';

if ($host === null || preg_match('/^[A-Za-z0-9_]{1,64}$/', $database) !== 1) {
    setupLog('DB_HOST is missing or DB_NAME is invalid: database setup skipped.');
    exit(1);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database),
        $setupUser,
        $setupPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]
    );
} catch (Throwable $exception) {
    // Only the error code is printed so that no credentials can leak into logs.
    setupLog('Could not connect to the database (code ' . $exception->getCode() . ').');
    exit(1);
}

setupLog('Connected to the database.');

$root = dirname(__DIR__);

try {
    // 1. books table and the six fictional sample books.
    if (setupTableExists($pdo, $database, 'books')) {
        setupLog('books table already exists: left unchanged.');
    } else {
        foreach (setupStatements($root . '/database/paper_trail_books.sql') as $statement) {
            $pdo->exec($statement);
        }
        setupLog('books table created with sample books.');
    }

    // 2. users table.
    if (setupTableExists($pdo, $database, 'users')) {
        setupLog('users table already exists: left unchanged.');
    } else {
        foreach (setupStatements($root . '/database/migrations/001_create_users.sql') as $statement) {
            $pdo->exec($statement);
        }
        setupLog('users table created.');
    }

    // 3. Limited application account (only when it differs from the setup account).
    $appUser = setupEnv('DB_USER');
    $appPassword = setupEnv('DB_PASSWORD');

    if ($appUser !== null && $appPassword !== null && $appUser !== $setupUser) {
        if (preg_match('/^[A-Za-z0-9_]{1,32}$/', $appUser) !== 1) {
            throw new RuntimeException('DB_USER may only contain letters, digits and underscores.');
        }

        $quotedUser = $pdo->quote($appUser);
        $quotedPassword = $pdo->quote($appPassword);

        $pdo->exec("CREATE USER IF NOT EXISTS $quotedUser@'%' IDENTIFIED BY $quotedPassword");
        $pdo->exec("ALTER USER $quotedUser@'%' IDENTIFIED BY $quotedPassword");
        $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `$database`.`books` TO $quotedUser@'%'");
        $pdo->exec("GRANT SELECT, INSERT ON `$database`.`users` TO $quotedUser@'%'");
        setupLog('Application account ready with table-level permissions only.');
    } else {
        setupLog('No separate application account requested.');
    }

    // 4. Optional administrator.
    $adminEmail = setupEnv('ADMIN_EMAIL');
    $adminHash = setupEnv('ADMIN_PASSWORD_HASH');
    $adminPassword = setupEnv('ADMIN_PASSWORD');

    if ($adminEmail !== null && ($adminHash !== null || $adminPassword !== null)) {
        $adminEmail = strtolower(trim($adminEmail));

        if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('ADMIN_EMAIL is not a valid email address.');
        }

        if ($adminHash === null) {
            if (strlen($adminPassword) < 15 || strlen($adminPassword) > 72) {
                throw new RuntimeException('ADMIN_PASSWORD must be 15 to 72 characters.');
            }

            $adminHash = password_hash($adminPassword, PASSWORD_DEFAULT);
        } elseif (password_get_info($adminHash)['algo'] === null) {
            throw new RuntimeException('ADMIN_PASSWORD_HASH is not a password hash.');
        }

        $find = $pdo->prepare('SELECT user_id FROM users WHERE email = :email');
        $find->execute(['email' => $adminEmail]);

        if ($find->fetch() === false) {
            $insert = $pdo->prepare(
                "INSERT INTO users (full_name, email, password_hash, role)
                 VALUES ('Administrator', :email, :hash, 'admin')"
            );
            $insert->execute(['email' => $adminEmail, 'hash' => $adminHash]);
            setupLog('Administrator account created.');
        } else {
            $promote = $pdo->prepare("UPDATE users SET role = 'admin' WHERE email = :email");
            $promote->execute(['email' => $adminEmail]);
            setupLog('Account already exists: role set to admin, password unchanged.');
        }
    } else {
        setupLog('No administrator requested (ADMIN_EMAIL and ADMIN_PASSWORD not set).');
    }
} catch (Throwable $exception) {
    // Our own validation messages are safe to print; database errors show only class and code.
    $detail = $exception instanceof RuntimeException
        ? $exception->getMessage()
        : get_class($exception) . ' (code ' . $exception->getCode() . ')';
    setupLog('Setup stopped: ' . $detail);
    exit(1);
}

setupLog('Database setup finished.');
exit(0);
