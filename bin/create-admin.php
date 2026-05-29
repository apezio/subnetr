#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script is CLI only.\n");
    exit(1);
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';

use App\AuditLog;
use App\Db;

function prompt(string $label, bool $hidden = false): string
{
    fwrite(STDOUT, $label);
    if ($hidden && function_exists('readline_callback_handler_install')) {
        // Best-effort: turn off echo on POSIX terminals.
        system('stty -echo');
        $line = rtrim((string) fgets(STDIN), "\r\n");
        system('stty echo');
        fwrite(STDOUT, "\n");
        return $line;
    }
    return rtrim((string) fgets(STDIN), "\r\n");
}

$username = trim(prompt("Username [a-z0-9._-]: "));
if (!preg_match('/^[a-z0-9._-]{1,64}$/', $username)) {
    fwrite(STDERR, "Invalid username.\n");
    exit(1);
}

$display = trim(prompt("Display name: "));
if ($display === '') {
    fwrite(STDERR, "Display name required.\n");
    exit(1);
}

$p1 = prompt("Password (≥ 12 chars, input hidden): ", true);
$p2 = prompt("Confirm password: ", true);
if ($p1 !== $p2) {
    fwrite(STDERR, "Passwords do not match.\n");
    exit(1);
}
if (strlen($p1) < 12) {
    fwrite(STDERR, "Password too short.\n");
    exit(1);
}

$existing = Db::row('SELECT id FROM admins WHERE username = :u', ['u' => $username]);
if ($existing) {
    fwrite(STDERR, "Admin '$username' already exists.\n");
    exit(1);
}

$hash = password_hash($p1, PASSWORD_ARGON2ID);
Db::exec(
    'INSERT INTO admins (username, password_hash, display_name, is_active, created_at)
     VALUES (:u, :h, :d, 1, :t)',
    ['u' => $username, 'h' => $hash, 'd' => $display, 't' => Db::now()]
);
$id = (int) Db::pdo()->lastInsertId();

AuditLog::record(
    'admin.create',
    'admin',
    $username,
    "Created admin $username via CLI bootstrap",
    null,
    null,
    ['id' => $id, 'username' => $username, 'display_name' => $display, 'source' => 'cli']
);

fwrite(STDOUT, "Created admin #$id '$username'.\n");
