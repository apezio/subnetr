<?php
declare(strict_types=1);

// Tiny assertion-based runner. Run with: php tests/run.php
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';

$pass = 0; $fail = 0; $failures = [];

function check(string $name, bool $ok, ?string $detail = null): void
{
    global $pass, $fail, $failures;
    if ($ok) {
        $pass++;
    } else {
        $fail++;
        $failures[] = $name . ($detail !== null ? " — $detail" : '');
    }
}

foreach (glob(APP_ROOT . '/tests/*_test.php') as $f) {
    require $f;
}

echo "\n--- Test run ---\n";
echo "passed: $pass\n";
echo "failed: $fail\n";
if ($fail > 0) {
    foreach ($failures as $msg) {
        echo "  ✗ $msg\n";
    }
    exit(1);
}
exit(0);
