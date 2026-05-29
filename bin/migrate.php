#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';

use App\Db;

$pdo = Db::pdo();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    name        TEXT PRIMARY KEY,
    applied_at  TEXT NOT NULL
)');

$applied = array_flip(array_column(
    $pdo->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_ASSOC),
    'name'
));

$files = glob(APP_ROOT . '/migrations/*.sql');
sort($files);

$ran = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (isset($applied[$name])) {
        continue;
    }
    fwrite(STDOUT, "applying $name ... ");
    $sql = file_get_contents($file);
    if ($sql === false) {
        fwrite(STDERR, "\ncannot read $file\n");
        exit(1);
    }
    try {
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $stmt = $pdo->prepare('INSERT INTO schema_migrations (name, applied_at) VALUES (:n, :t)');
        $stmt->execute(['n' => $name, 't' => gmdate('Y-m-d H:i:s')]);
        $pdo->commit();
        fwrite(STDOUT, "ok\n");
        $ran++;
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "FAILED\n  " . $e->getMessage() . "\n");
        exit(1);
    }
}

fwrite(STDOUT, $ran === 0 ? "Nothing to do.\n" : "Applied $ran migration(s).\n");
