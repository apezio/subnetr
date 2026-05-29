#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script is CLI only.\n");
    exit(1);
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';

use App\ApiToken;
use App\AuditLog;
use App\Db;

/**
 * Usage:
 *   php bin/create-api-token.php <username> [label] [--write]
 *
 * Mints an API token for an existing admin, stores only its hash, and prints
 * the plaintext ONCE. Pass --write to grant description-write capability;
 * tokens are read-only by default.
 */

$args  = array_slice($argv, 1);
$write = false;
$rest  = [];
foreach ($args as $arg) {
    if ($arg === '--write') {
        $write = true;
    } else {
        $rest[] = $arg;
    }
}

$username = trim((string) ($rest[0] ?? ''));
$label    = trim((string) ($rest[1] ?? ''));

if ($username === '') {
    fwrite(STDERR, "Usage: php bin/create-api-token.php <username> [label] [--write]\n");
    exit(1);
}

$admin = Db::row('SELECT id, username, is_active FROM admins WHERE username = :u', ['u' => $username]);
if ($admin === null) {
    fwrite(STDERR, "No such admin: $username\n");
    exit(1);
}
if ((int) $admin['is_active'] !== 1) {
    fwrite(STDERR, "Admin '$username' is disabled; tokens for it would be rejected.\n");
    exit(1);
}

$adminId   = (int) $admin['id'];
$plaintext = bin2hex(random_bytes(32));

Db::exec(
    'INSERT INTO api_tokens (admin_id, token_hash, label, can_write, is_active, created_at)
     VALUES (:a, :h, :l, :w, 1, :t)',
    [
        'a' => $adminId,
        'h' => ApiToken::hashToken($plaintext),
        'l' => $label,
        'w' => $write ? 1 : 0,
        't' => Db::now(),
    ]
);
$id = (int) Db::pdo()->lastInsertId();

AuditLog::record(
    'apitoken.create',
    'apitoken',
    $username,
    'Created API token #' . $id . ($write ? ' (read-write)' : ' (read-only)') . ' via CLI',
    null,
    null,
    ['id' => $id, 'admin_id' => $adminId, 'label' => $label, 'can_write' => $write ? 1 : 0, 'source' => 'cli']
);

fwrite(STDOUT, "Created API token #$id for '$username'" . ($write ? ' (read-write).' : ' (read-only).') . "\n");
fwrite(STDOUT, "Token (shown once — store it now):\n\n    $plaintext\n\n");
fwrite(STDOUT, "Use it as:  Authorization: Bearer $plaintext\n");
