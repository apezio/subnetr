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
use App\PowerDns;
use App\ReverseDns;

const USAGE = <<<'TXT'
Usage: php bin/dns-ptr-cleanup.php [options]

Drains the PTR-cleanup queue: for each IPv4 subnet that was freed (status back to
'available' with ptr_clear_needed = 1), deletes the reverse-DNS PTR records on
PowerDNS for the addresses inside that subnet's range, then clears the flag.

The flag is set by the Subnetr UI on a non-available -> available transition (full edit
and bulk status change). Create/import/split/join/merge never enqueue.

Default mode is DRY RUN — only read-only GETs hit PowerDNS and nothing is deleted or
written. Pass --commit to actually delete PTRs and clear flags (this is what the cron
runs hourly).

Options:
    --commit      delete PTRs on PowerDNS and clear the queue flag (otherwise dry-run)
    --verbose     list every PTR name and skipped/non-standard reverse zone
    -h, --help    show this help

Exit codes:
    0   success (clean dry-run, or all queued subnets processed)
    1   one or more subnets could not be processed (PowerDNS error) — flags left set
    2   bad CLI args, or config/powerdns.php missing/invalid
TXT;

// --- argv parsing ---
$commit  = false;
$verbose = false;
foreach (array_slice($argv, 1) as $a) {
    switch ($a) {
        case '-h': case '--help': fwrite(STDOUT, USAGE . "\n"); exit(0);
        case '--commit':  $commit  = true; break;
        case '--verbose': $verbose = true; break;
        default:
            fwrite(STDERR, "Unknown argument: $a\n\n" . USAGE . "\n");
            exit(2);
    }
}

// --- load PowerDNS config (read directly; App\Config only knows config.php) ---
$cfgPath = APP_ROOT . '/config/powerdns.php';
if (!is_file($cfgPath)) {
    fwrite(STDERR, "Missing config/powerdns.php — copy config/powerdns.sample.php and fill in api_key.\n");
    exit(2);
}
$pdnsCfg = require $cfgPath;
if (!is_array($pdnsCfg)) {
    fwrite(STDERR, "config/powerdns.php must return an array.\n");
    exit(2);
}
try {
    $pdns = new PowerDns($pdnsCfg);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

// --- the queue ---
$queued = Db::all(
    "SELECT id, prefix, start_addr, end_addr, description
       FROM subnets
      WHERE family = 'v4' AND status = 'available' AND ptr_clear_needed = 1
      ORDER BY start_addr"
);

$mode = $commit ? 'COMMIT' : 'DRY RUN';
fwrite(STDOUT, "Mode: $mode\n");
if ($queued === []) {
    fwrite(STDOUT, "Nothing queued for PTR cleanup.\n");
    exit(0);
}
fwrite(STDOUT, count($queued) . " subnet(s) queued.\n");

// --- map the server's standard reverse zones to their uint32 ranges (once) ---
try {
    $zones = $pdns->listZones();
} catch (\Throwable $e) {
    fwrite(STDERR, "Could not list PowerDNS zones: " . $e->getMessage() . "\n");
    exit(1);
}

$revZones = [];   // list of ['id'=>, 'name'=>, 'start'=>, 'end'=>]
$skipped  = [];   // non-standard reverse zones we can't map (RFC 2317 / ip6.arpa)
foreach ($zones as $z) {
    $name = (string) ($z['name'] ?? '');
    $id   = (string) ($z['id'] ?? $name);
    if (stripos($name, 'in-addr.arpa') === false) {
        continue;                                            // not a v4 reverse zone
    }
    $range = ReverseDns::zoneNameToRange($name);
    if ($range === null) {
        $skipped[] = $name;
        continue;
    }
    $revZones[] = ['id' => $id, 'name' => $name, 'start' => $range[0], 'end' => $range[1]];
}
if ($skipped !== []) {
    fwrite(STDOUT, sprintf("Note: skipping %d non-standard reverse zone(s) (RFC 2317/ip6.arpa) — clear those manually.\n", count($skipped)));
    if ($verbose) {
        foreach ($skipped as $s) { fwrite(STDOUT, "    skip zone: $s\n"); }
    }
}

// --- build the per-subnet plan, caching each zone's rrsets across subnets ---
$rrsetCache = [];                                            // zoneId => list<rrset>
$plans      = [];                                            // each: subnet + byZone[zoneId] => ['name'=>, 'names'=>[]]

foreach ($queued as $row) {
    $start = (int) $row['start_addr'];
    $end   = (int) $row['end_addr'];
    $cidr  = IpMath::formatCidr($start, (int) $row['prefix']);
    $byZone = [];
    $total  = 0;
    $error  = null;

    foreach ($revZones as $z) {
        if (!IpMath::overlaps($start, $end, $z['start'], $z['end'])) {
            continue;
        }
        try {
            if (!array_key_exists($z['id'], $rrsetCache)) {
                $rrsetCache[$z['id']] = $pdns->getZoneRrsets($z['id']);
            }
        } catch (\Throwable $e) {
            $error = "zone {$z['name']}: " . $e->getMessage();
            break;
        }
        $names = [];
        foreach ($rrsetCache[$z['id']] as $rr) {
            if (strtoupper((string) ($rr['type'] ?? '')) !== 'PTR') {
                continue;
            }
            $ip = ReverseDns::ptrNameToInt((string) ($rr['name'] ?? ''));
            if ($ip !== null && $ip >= $start && $ip <= $end) {
                $names[] = (string) $rr['name'];
            }
        }
        if ($names !== []) {
            $byZone[$z['id']] = ['name' => $z['name'], 'names' => $names];
            $total += count($names);
        }
    }

    $plans[] = [
        'id' => (int) $row['id'], 'cidr' => $cidr,
        'description' => (string) $row['description'],
        'byZone' => $byZone, 'total' => $total, 'error' => $error,
    ];
}

// --- report ---
fwrite(STDOUT, "\n");
$plannedDeletes = 0;
foreach ($plans as $p) {
    if ($p['error'] !== null) {
        fwrite(STDOUT, sprintf("  %-18s  %s\n      ERROR: %s\n", $p['cidr'], $p['description'], $p['error']));
        continue;
    }
    $plannedDeletes += $p['total'];
    fwrite(STDOUT, sprintf("  %-18s  %-40s  %d PTR(s)\n", $p['cidr'], $p['description'], $p['total']));
    if ($verbose) {
        foreach ($p['byZone'] as $z) {
            foreach ($z['names'] as $n) {
                fwrite(STDOUT, "      - $n  (zone {$z['name']})\n");
            }
        }
    }
}

// --- dry run stops here ---
if (!$commit) {
    fwrite(STDOUT, "\n(dry run: would delete $plannedDeletes PTR record(s) across " . count($plans) . " subnet(s); use --commit to apply)\n");
    $hadErrors = (bool) array_filter($plans, static fn ($p) => $p['error'] !== null);
    exit($hadErrors ? 1 : 0);
}

// --- commit: delete per subnet, clear the flag only on that subnet's success ---
$deletedTotal = 0;
$cleared      = 0;
$failed       = 0;
foreach ($plans as $p) {
    if ($p['error'] !== null) {
        fwrite(STDERR, "  {$p['cidr']}: skipped (flag left set) — {$p['error']}\n");
        $failed++;
        continue;
    }
    try {
        $names = [];
        foreach ($p['byZone'] as $zoneId => $z) {
            $pdns->deleteRrsets($zoneId, $z['names']);
            foreach ($z['names'] as $n) { $names[] = $n; }
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, "  {$p['cidr']}: PowerDNS delete failed (flag left set) — " . $e->getMessage() . "\n");
        $failed++;
        continue;                                            // do NOT clear the flag — retried next run
    }

    // Deletes for this subnet succeeded → clear the queue flag and audit it.
    Db::exec(
        'UPDATE subnets SET ptr_clear_needed = 0, ptr_cleared_at = :t WHERE id = :id',
        ['t' => Db::now(), 'id' => $p['id']]
    );
    AuditLog::record(
        'dns.ptr_clear', 'subnet', $p['cidr'],
        "Cleared {$p['total']} PTR record(s) for freed subnet {$p['cidr']}",
        null, null,
        ['subnet_id' => $p['id'], 'deleted' => $p['total'],
         'zones' => array_values(array_map(static fn ($z) => $z['name'], $p['byZone'])),
         'names' => $names]
    );
    $deletedTotal += $p['total'];
    $cleared++;
}

fwrite(STDOUT, "\nCommitted: deleted $deletedTotal PTR record(s), cleared $cleared subnet(s)"
    . ($failed > 0 ? ", $failed failed (flags left set for retry)" : '') . ".\n");
exit($failed > 0 ? 1 : 0);
