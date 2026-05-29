# Stage 9 — PowerDNS PTR cleanup for freed subnets

**Checkpoint:** "Free an IPv4 subnet in the UI (status → `available`) and it
is enqueued for reverse-DNS cleanup. An hourly cron drains the queue: it
deletes the PTR records on PowerDNS for the addresses inside that subnet's
range, clears the flag, and writes a `dns.ptr_clear` audit row. Default mode
is dry-run; `--commit` actually deletes. Re-running after a successful commit
reports `Nothing queued`."

## What shipped

```
migrations/007_stage9_ptr_clear.sql   adds subnets.ptr_clear_needed (0/1) +
                                      subnets.ptr_cleared_at, partial index
app/ReverseDns.php                    pure in-addr.arpa math (ptrName,
                                      ptrNameToInt, zoneNameToRange)
app/PowerDns.php                      zero-dep curl client (listZones,
                                      getZoneRrsets, deleteRrsets)
bin/dns-ptr-cleanup.php               CLI queue drainer (dry-run by default)
config/powerdns.sample.php            template for config/powerdns.php
app/Controllers/SubnetController.php  sets the flag on free transitions
tests/ReverseDns_test.php             unit tests for the reverse-DNS math
```

## How it works

### Enqueue (event-driven, in the UI)

The flag is set **only** when an existing subnet transitions to `available`
from a non-available status — i.e. it is genuinely freed/cancelled. The single
decision point is `SubnetController::freedToAvailable($old, $new)`, called from
the two write paths that can change status:

- `update()` — the full edit form.
- `bulk()` `status` case — bulk status change.

Create / import / split / join / merge **never** enqueue: they insert *new*
`available` rows, and `bin/import-subnets.php` stamps the entire imported tree
`available`. An "all available subnets" sweep would therefore try to wipe PTRs
for everything — the event-driven flag avoids that. Existing rows start at
`ptr_clear_needed = 0`; there is no backfill.

### Drain (hourly cron)

`bin/dns-ptr-cleanup.php`:

1. Selects the queue:
   `family='v4' AND status='available' AND ptr_clear_needed=1`.
   (The `status='available'` guard means a subnet re-assigned after being
   queued is skipped; its stale flag stays inert until it is freed again.)
2. Lists PowerDNS zones once and maps each standard reverse zone (`/8`, `/16`,
   `/24`) to its uint32 range. Non-standard zones (RFC 2317 classless like
   `128-28.129.19.65.in-addr.arpa.`, or `ip6.arpa`) are **logged and skipped** —
   clear those manually.
3. For each queued subnet, finds the overlapping reverse zones, fetches their
   rrsets (cached across subnets), and keeps the `PTR` rrsets whose decoded IP
   falls inside the subnet's `start_addr`–`end_addr` range. **Only PTRs that
   actually exist are matched** — addresses with no PTR contribute nothing, so a
   `/29` with one PTR reports "1 PTR", not 8.
4. `--commit`: deletes the matched PTRs per zone, then per subnet sets
   `ptr_clear_needed=0`, stamps `ptr_cleared_at`, and writes a `dns.ptr_clear`
   audit row naming the deleted records. The flag is cleared **only after** that
   subnet's deletes succeed — a PowerDNS error leaves the flag set (retried next
   hour), logs to STDERR, and the run exits non-zero, while other subnets still
   process.

## Configuration

`config/powerdns.php` (gitignored) — copy from `config/powerdns.sample.php`:

```php
return [
    'api_url'    => 'http://pdns.example.com:8081',
    'api_key'    => '<X-API-Key>',   // the PowerDNS HTTP API key (X-API-Key header)
    'server_id'  => 'localhost',
    'verify_tls' => true,            // honoured only when api_url is https
    'timeout'    => 10,
];
```

Read directly by the CLI (not via `App\Config`, which only knows `config.php`).
The constructor rejects an empty key or the literal `CHANGE_ME`, so it fails
loudly rather than making unauthenticated calls.

## Operating

The DB is owned by the php-fpm user (`apache`); run everything as that user.

```sh
# one-time: apply the migration
sudo -u apache php bin/migrate.php

# preview — read-only GETs against PowerDNS, deletes nothing
sudo -u apache php bin/dns-ptr-cleanup.php
sudo -u apache php bin/dns-ptr-cleanup.php --verbose   # list every PTR name + skipped zones

# delete for real (what the cron runs)
sudo -u apache php bin/dns-ptr-cleanup.php --commit
```

Exit codes: `0` clean · `1` one or more subnets failed (flags left set) ·
`2` bad args or missing/invalid `config/powerdns.php`.

### Cron (installed under `apache`)

```
# Subnetr: hourly PTR cleanup for freed IPv4 subnets (bin/dns-ptr-cleanup.php)
23 * * * * /usr/bin/php /var/www/subnetr/bin/dns-ptr-cleanup.php --commit >> /var/www/subnetr/var/log/dns-ptr-cleanup.log 2>&1
```

Inspect with `sudo -u apache crontab -l`; output appends to
`var/log/dns-ptr-cleanup.log`.

## Verified end-to-end (2026-05-29)

Freed `23.179.96.56/29` in the UI → queued. Dry-run reported `1 PTR`
(`58.96.179.23.in-addr.arpa.` → `23.179.96.58`; the other 7 addresses had no
PTR). `--commit` deleted it, cleared the flag (`ptr_cleared_at` stamped), and
wrote the `dns.ptr_clear` audit row. PowerDNS auth confirmed (129 zones, 123
IPv4 reverse zones, all `/24`).
