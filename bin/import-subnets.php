#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';

use App\AuditLog;
use App\Db;
use App\IpMath;
use App\IpMath6;

const USAGE = <<<'TXT'
Usage: php bin/import-subnets.php [options] [<file>|-]

Reads one record per line:
    <cidr> <description...> <last_modified_date>
Lines starting with '#' and blank lines are ignored. The description may
contain spaces; the last 1 or 2 whitespace tokens are parsed as the date
in this order: YYYY-MM-DD, YYYY-MM-DD HH:MM:SS, RFC 3339, or 10-digit
unix timestamp. The CIDR must be aligned (10.0.0.5/24 is rejected).

Default mode is DRY RUN — nothing is written unless --commit is passed.

Options:
    --commit                  actually write to the database (otherwise dry-run)
    --admin=<username>        record modified_by as this admin (must already exist);
                              if omitted, a reserved 'importer' admin is used
                              (auto-created on first commit if missing)
    --continue-on-error       don't abort on validation errors — still rejects
                              bad lines, but commits the valid ones (requires --commit)
    --commit-partial          alias for --continue-on-error (explicit form)
    -h, --help                show this help

Exit codes:
    0   clean dry-run, or clean commit
    1   validation errors prevented commit (or were present in dry-run)
    2   bad CLI args / I/O error
TXT;

// --- argv parsing ---
$dryRun          = true;
$adminUser       = null;
$continueOnError = false;
$fileArg         = '-';
$args = array_slice($argv, 1);
foreach ($args as $a) {
    if ($a === '-h' || $a === '--help') { fwrite(STDOUT, USAGE . "\n"); exit(0); }
    if ($a === '--dry-run')              { $dryRun = true;          continue; }
    if ($a === '--commit')               { $dryRun = false;         continue; }
    if ($a === '--continue-on-error')    { $continueOnError = true; continue; }
    if ($a === '--commit-partial')       { $continueOnError = true; continue; }
    if (str_starts_with($a, '--admin=')) { $adminUser = substr($a, 8); continue; }
    if ($a === '-' || $a[0] !== '-')     { $fileArg = $a;           continue; }
    fwrite(STDERR, "Unknown argument: $a\n\n" . USAGE . "\n");
    exit(2);
}

// --- read source ---
if ($fileArg === '-') {
    $sourceName = 'stdin';
    $contents = stream_get_contents(STDIN);
} else {
    if (!is_file($fileArg) || !is_readable($fileArg)) {
        fwrite(STDERR, "Cannot read file: $fileArg\n");
        exit(2);
    }
    $sourceName = realpath($fileArg) ?: $fileArg;
    $contents = file_get_contents($fileArg);
}
if ($contents === false) {
    fwrite(STDERR, "Failed to read input.\n");
    exit(2);
}
$lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];

// --- pick modified_by admin ---
$adminId = null;
if ($adminUser !== null) {
    $row = Db::row('SELECT id, is_active FROM admins WHERE username = :u', ['u' => $adminUser]);
    if (!$row) {
        fwrite(STDERR, "Admin '$adminUser' does not exist.\n");
        exit(2);
    }
    $adminId = (int) $row['id'];
} else {
    $row = Db::row("SELECT id FROM admins WHERE username = 'importer'");
    if ($row) {
        $adminId = (int) $row['id'];
    } else {
        // Will be auto-created at commit time. Leave $adminId null for now.
    }
}

// --- parse + validate ---
$records = [];      // valid parsed records, ready to insert
$errors  = [];      // ['line'=>N, 'kind'=>'..', 'raw'=>'..', 'msg'=>'..']
$skips   = [];      // already-exists rows — not errors
$seenInBatch = []; // ['family,start,prefix' => lineNo]

foreach ($lines as $idx => $raw) {
    $lineNo = $idx + 1;
    $line = trim($raw);
    if ($line === '' || $line[0] === '#') continue;

    $tokens = preg_split('/\s+/', $line) ?: [];
    if (count($tokens) < 3) {
        $errors[] = ['line' => $lineNo, 'kind' => 'malformed', 'raw' => $line, 'msg' => 'expected: <cidr> <description...> <date>'];
        continue;
    }

    $cidrTok = $tokens[0];
    [$dateOk, $dateUTC, $dateTokens] = tryDate($tokens);
    if (!$dateOk) {
        $errors[] = ['line' => $lineNo, 'kind' => 'bad-date', 'raw' => $line,
                     'msg'  => "could not parse a date from the last token(s): '" . implode(' ', array_slice($tokens, -2)) . "'"];
        continue;
    }
    $descTokens = array_slice($tokens, 1, count($tokens) - 1 - $dateTokens);
    if ($descTokens === []) {
        $errors[] = ['line' => $lineNo, 'kind' => 'malformed', 'raw' => $line, 'msg' => 'description is empty'];
        continue;
    }
    $description = implode(' ', $descTokens);
    $truncated = false;
    if (mb_strlen($description) > 100) {
        $description = mb_substr($description, 0, 100);
        $truncated   = true;
    }

    $cidr = IpMath::parseCidrAny($cidrTok);
    if ($cidr === null) {
        $errors[] = ['line' => $lineNo, 'kind' => 'bad-cidr', 'raw' => $line,
                     'msg' => "'$cidrTok' is not a valid aligned IPv4 or IPv6 CIDR"];
        continue;
    }
    $isV6 = $cidr['family'] === 'v6';

    // In-batch dedup key + human CIDR string, both family-aware. v6 carries its
    // bounds in start_bin/end_bin (16-byte binary); v4 in int start/end.
    if ($isV6) {
        $key     = 'v6,' . bin2hex($cidr['start_bin']) . ',' . $cidr['prefix'];
        $cidrStr = IpMath6::formatCidr($cidr['start_bin'], $cidr['prefix']);
    } else {
        $key     = 'v4,' . $cidr['start'] . ',' . $cidr['prefix'];
        $cidrStr = IpMath::formatCidr($cidr['start'], $cidr['prefix']);
    }
    if (isset($seenInBatch[$key])) {
        $errors[] = ['line' => $lineNo, 'kind' => 'dup-in-batch', 'raw' => $line,
                     'msg' => "duplicate CIDR; first seen at line {$seenInBatch[$key]}"];
        continue;
    }
    $seenInBatch[$key] = $lineNo;

    $records[] = [
        'line'      => $lineNo,
        'raw'       => $line,
        'family'    => $cidr['family'],
        'prefix'    => $cidr['prefix'],
        'start'     => $isV6 ? 0 : $cidr['start'],   // v6 rows use the 0 sentinel
        'end'       => $isV6 ? 0 : $cidr['end'],
        'start_bin' => $isV6 ? $cidr['start_bin'] : null,
        'end_bin'   => $isV6 ? $cidr['end_bin'] : null,
        'cidr_str'  => $cidrStr,
        'description' => $description,
        'truncated' => $truncated,
        'date_utc'  => $dateUTC,
    ];
}

// --- existence + overlap checks against DB (per record) ---
$inserts = [];
foreach ($records as $r) {
    $isV6 = $r['family'] === 'v6';
    // Existing same block? → skip-existing. (v4 keys on start_addr, v6 on start_v6.)
    $existing = $isV6
        ? Db::row('SELECT id FROM subnets WHERE family = "v6" AND start_v6 = :s AND prefix = :p',
            ['s' => $r['start_bin'], 'p' => $r['prefix']])
        : Db::row('SELECT id FROM subnets WHERE family = "v4" AND start_addr = :s AND prefix = :p',
            ['s' => $r['start'], 'p' => $r['prefix']]);
    if ($existing) {
        $skips[] = $r + ['existing_id' => (int)$existing['id']];
        continue;
    }
    // Overlap with anything else?
    $clash = $isV6
        ? Db::row('SELECT id, start_v6, prefix FROM subnets
                   WHERE family = "v6" AND start_v6 <= :e AND end_v6 >= :s LIMIT 1',
            ['s' => $r['start_bin'], 'e' => $r['end_bin']])
        : Db::row('SELECT id, start_addr, prefix FROM subnets
                   WHERE family = "v4" AND start_addr <= :e AND end_addr >= :s LIMIT 1',
            ['s' => $r['start'], 'e' => $r['end']]);
    if ($clash) {
        $clashCidr = $isV6
            ? IpMath6::formatCidr((string)$clash['start_v6'], (int)$clash['prefix'])
            : IpMath::formatCidr((int)$clash['start_addr'], (int)$clash['prefix']);
        $errors[] = [
            'line' => $r['line'], 'kind' => 'overlap', 'raw' => $r['raw'],
            'msg'  => 'overlaps existing subnet ' . $clashCidr . ' (id #' . (int)$clash['id'] . ')',
        ];
        continue;
    }
    $inserts[] = $r;
}

// --- report ---
$summary = [
    'parsed'         => count($records) + count($errors) + count(array_filter($errors, static fn ($e) => false /* malformed counted above */)),
    'to_insert'      => count($inserts),
    'skip_existing'  => count($skips),
    'errors'         => count($errors),
    'truncated_desc' => count(array_filter($records, static fn ($r) => $r['truncated'])),
];

fwrite(STDOUT, "Source: $sourceName\n");
fwrite(STDOUT, sprintf(
    "Parsed: %d valid, %d skip-existing, %d errors%s\n",
    $summary['to_insert'],
    $summary['skip_existing'],
    $summary['errors'],
    $summary['truncated_desc'] > 0 ? " (description truncated on {$summary['truncated_desc']} row(s))" : ''
));

if ($errors !== []) {
    fwrite(STDOUT, "\nErrors:\n");
    foreach ($errors as $e) {
        fwrite(STDOUT, sprintf("  line %d  [%s]  %s\n      %s\n",
            $e['line'], $e['kind'], $e['msg'], $e['raw']));
    }
}
if ($skips !== []) {
    fwrite(STDOUT, "\nAlready exist (skipped):\n");
    foreach ($skips as $s) {
        fwrite(STDOUT, sprintf("  line %d  %s  (id #%d)\n", $s['line'], $s['cidr_str'], $s['existing_id']));
    }
}
if ($inserts !== []) {
    fwrite(STDOUT, "\nReady to insert:\n");
    foreach ($inserts as $r) {
        fwrite(STDOUT, sprintf("  line %d  %-18s  %-20s  %s\n",
            $r['line'], $r['cidr_str'], $r['date_utc'], $r['description']));
    }
}

// --- decide whether to commit ---
$mode = $dryRun ? 'DRY RUN' : 'COMMIT';
fwrite(STDOUT, "\nMode: $mode\n");

if ($dryRun) {
    fwrite(STDOUT, $inserts !== [] ? "(use --commit to apply " . count($inserts) . " row(s))\n" : "(nothing to do)\n");
    exit($errors !== [] ? 1 : 0);
}

if ($errors !== [] && !$continueOnError) {
    fwrite(STDERR, "\nABORTED: " . count($errors) . " error(s) — pass --continue-on-error to insert the valid rows.\n");
    exit(1);
}

if ($inserts === []) {
    fwrite(STDOUT, "Nothing to insert.\n");
    exit($errors !== [] ? 1 : 0);
}

// --- auto-create reserved 'importer' admin if needed ---
if ($adminId === null) {
    $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_ARGON2ID); // unreachable login
    Db::exec(
        "INSERT INTO admins (username, password_hash, display_name, is_active, created_at)
         VALUES ('importer', :h, 'Bulk importer', 0, :t)",
        ['h' => $hash, 't' => Db::now()]
    );
    $adminId = (int) Db::pdo()->lastInsertId();
    fwrite(STDOUT, "Auto-created reserved 'importer' admin (id=$adminId, is_active=0)\n");
}

// --- commit transactionally ---
$batchUuid = bin2hex(random_bytes(8));
$inserted  = 0;
Db::transaction(function () use ($inserts, $adminId, $batchUuid, $sourceName, &$inserted): void {
    foreach ($inserts as $r) {
        Db::exec(
            'INSERT INTO subnets
                (family, prefix, start_addr, end_addr, start_v6, end_v6,
                 description, status, assignment, notes,
                 created_at, modified_at, modified_by)
             VALUES (:f, :p, :s, :e, :s6, :e6, :d, "available", "", NULL, :t, :t, :me)',
            [
                'f' => $r['family'], 'p' => $r['prefix'],
                's' => $r['start'],  'e' => $r['end'],
                's6' => $r['start_bin'] ?? null, 'e6' => $r['end_bin'] ?? null,
                'd' => $r['description'],
                't' => $r['date_utc'],
                'me' => $adminId,
            ]
        );
        $newId = (int) Db::pdo()->lastInsertId();
        AuditLog::record(
            'import.subnet', 'subnet', $r['cidr_str'],
            "Imported $r[cidr_str] from $sourceName (original last_modified=$r[date_utc])",
            $adminId,
            null,
            ['id' => $newId, 'source' => $sourceName, 'line' => $r['line'], 'batch_uuid' => $batchUuid,
             'description' => $r['description'], 'truncated_description' => $r['truncated']]
        );
        $inserted++;
    }
});

AuditLog::record(
    'import.run', 'import', $batchUuid,
    "Imported $inserted subnet(s) from $sourceName" . ($errors !== [] ? " ({$summary['errors']} skipped due to errors)" : ''),
    $adminId,
    null,
    ['source' => $sourceName, 'inserted' => $inserted,
     'skip_existing' => count($skips), 'errors' => count($errors)]
);

fwrite(STDOUT, "\nCommitted: $inserted row(s) inserted.\n");
exit($errors !== [] && !$continueOnError ? 1 : 0);


// ---------- helpers ----------

/**
 * Try to parse the date from the last 1 or 2 whitespace tokens.
 * @param list<string> $tokens
 * @return array{0:bool,1:string,2:int}   [ok, normalized UTC 'Y-m-d H:i:s', tokens consumed]
 */
function tryDate(array $tokens): array
{
    for ($n = 1; $n <= 2; $n++) {
        if (count($tokens) < $n + 2) continue; // need CIDR + ≥1 desc + N date tokens
        $candidate = implode(' ', array_slice($tokens, -$n));
        $parsed = tryDateString($candidate);
        if ($parsed !== null) {
            return [true, $parsed, $n];
        }
    }
    return [false, '', 0];
}

function tryDateString(string $s): ?string
{
    $s = trim($s);
    if ($s === '') return null;

    // Unix timestamp (10 digits, 2001-09-09 .. 2099-12-31 range)
    if (ctype_digit($s) && strlen($s) === 10) {
        $i = (int) $s;
        if ($i >= 1000000000 && $i <= 4102444800) {
            return gmdate('Y-m-d H:i:s', $i);
        }
    }

    // Try strict formats. The leading '!' resets unspecified fields (hour/minute/second)
    // to zero rather than using the current wall-clock time. We round-trip via format()
    // to reject lenient parses (e.g. '2024-13-40' → DateTimeImmutable would normalize).
    $formats = ['!Y-m-d', '!Y-m-d H:i:s', '!Y-m-d\TH:i:sP', '!Y-m-d\TH:i:s\Z'];
    foreach ($formats as $fmt) {
        $dt = DateTimeImmutable::createFromFormat($fmt, $s);
        $cmp = ltrim($fmt, '!');
        if ($dt instanceof DateTimeImmutable && $dt->format($cmp) === $s) {
            return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
    }
    return null;
}
