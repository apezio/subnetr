# Stage 8 — Import script + cutover

**Checkpoint:** "Hand `bin/import-subnets.php` a fixture of `<cidr>
<description…> <last_modified_date>` lines and it produces an honest
dry-run report. Pass `--commit` to write atomically. Re-running the same
file is a no-op (everything classified as `skip-existing`). Every insert
gets an `import.subnet` audit row plus one `import.run` batch summary."

## What shipped

```
bin/import-subnets.php   ~280 LOC CLI: argv parsing, file/stdin source,
                         per-line validation, batch dedup, DB-existence
                         + overlap checks, strict date parsing, dry-run
                         report, transactional commit, audit hooks
deploy/DEPLOY.md         + "Bulk-import existing subnets" section
                         + "Cutover from existing IPplan" runbook
```

## Input format

```
<cidr>  <description...>  <last_modified_date>
```

- **First token** → CIDR. Must be aligned (`10.0.0.5/24` is rejected).
- **Last 1 or 2 whitespace tokens** → date. Probed in this order:
    - `YYYY-MM-DD`
    - `YYYY-MM-DD HH:MM:SS`
    - RFC 3339 (`YYYY-MM-DDTHH:MM:SS±HH:MM` or `…Z`)
    - 10-digit unix timestamp
- **Everything between** → description (single-space joined, capped at
  100 chars with a warning).
- Lines starting with `#` and blank lines are ignored.

## Subtle date-parsing fix

First pass used `DateTimeImmutable::createFromFormat('Y-m-d', '2024-03-12')`
and ended up with the *current wall-clock time* in unspecified
hour/minute/second fields — so dates without an explicit time were being
stored as `2024-03-12 16:02:04` etc.

Fix: prefix the format string with `!`. From the PHP manual: "If the
format contains a date but no time, the resulting time will be 00:00:00 if
`!` is in the format, otherwise the current time is used." Round-trip
check via `format($cmpFmt)` still rejects values that
`createFromFormat` would silently normalize (`2024-13-40` etc).

## CLI surface

```
Usage: php bin/import-subnets.php [options] [<file>|-]

  --commit                actually write to the database (default is dry-run)
  --admin=<username>      record modified_by as this admin (else 'importer')
  --continue-on-error     skip bad lines; commit the valid ones
  --commit-partial        alias for --continue-on-error
  -h, --help              show help

Exit codes:
  0   clean dry-run, or clean commit
  1   validation errors present (dry-run or aborted commit)
  2   bad CLI args / I/O error / unknown admin
```

`-` as the file argument reads stdin.

## Reserved `importer` admin

`subnets.modified_by` is `NOT NULL` and FK-references `admins.id`. If
`--admin` isn't passed, the script tries to find a `username='importer'`
row. If missing, it **auto-creates one with `is_active=0`** (so it can't
log in) on the first commit. That keeps the schema honest without forcing
the operator to pre-create a dummy user.

## Per-line classification

```
ok               → goes into `inserts`, gets inserted on commit
skip-existing    → same (family, start_addr, prefix) already in DB; not an error
err: malformed   → too few tokens, empty description
err: bad-cidr    → unparseable or unaligned
err: bad-date    → couldn't parse last 1 or 2 tokens as a valid date
err: dup-in-batch → same CIDR appeared earlier in the same file
err: overlap     → overlaps an existing managed subnet (excluding skip-existing)
truncated-description → description > 100 chars; truncated, warning issued
```

## Decisions

- **Dry-run is the default.** You have to type `--commit` to write. This
  makes the script safe to drop into a `cron` for "report drift" use cases
  later without risk.
- **Abort on errors by default** (no partial commit). `--continue-on-error`
  is the explicit opt-in to "insert what's valid, skip the rest."
- **`skip-existing` is not an error.** Re-running the same file should be
  idempotent and finish with exit 0. The audit `import.run` summary
  reports the skipped count separately.
- **Description truncation is silent at write-time but loud in the
  report.** Both the per-line `Ready to insert` listing and the summary
  flag truncated rows. The full original description isn't recoverable
  from the audit `after_json` either — only the (truncated) final value
  is stored. Document this in the runbook.
- **One `import.subnet` audit row per insert + one `import.run` batch
  summary** keyed by a generated UUID in `entity_ref`. Mirrors the bulk-
  action pattern from Stage 6.
- **Source filename appears verbatim in audit `summary`** so later
  drift-checks can trace each row back to its origin file.

## Verification

Fixture exercises every code path (10 lines):

```
10.10.0.0/24    customer FooBar primary block    2024-03-12
10.10.1.0/25    spare                            2025-11-04 09:33:12
192.168.0.0/16  internal management              1735689600
172.16.0.0/12   vpn block                        2024-07-04
10.10.0.0/24    duplicate within batch           2024-01-01
10.20.0.5/24    unaligned cidr                   2024-01-01
nonsense/24     bad cidr                         2024-01-01
10.30.0.0/24    bad date                         nope-not-a-date
10.0.0.0/8      overlaps existing 10.10.0.0/24   2024-01-01
10.10.1.0/25    re-listed first valid            2025-11-04 09:33:12
```

(Plus a pre-seeded `10.10.0.0/24` so the first line tests "already-exists".)

| Run | Outcome |
| --- | --- |
| dry-run (no flag) | report: 3 valid, 1 skip-existing, 6 errors. exit 1. DB unchanged. |
| `--commit` (no `--continue-on-error`) | "ABORTED: 6 error(s)". exit 1. DB unchanged. |
| `--commit --continue-on-error` | Auto-creates `importer` admin. Inserts 3 valid rows (10.10.1.0/25, 192.168.0.0/16, 172.16.0.0/12). exit 0. |
| Re-run same file with `--commit --continue-on-error` | All 4 valid rows now classified `skip-existing`. "Nothing to insert." exit 0. |
| Description > 100 chars | Truncated to 100 in DB, summary line flags `"truncated on 1 row"`. |
| stdin (`echo ... \| ... -`) | Single record inserted. |
| `--admin=alice` (real user) | `modified_by` = alice's id. |
| `--admin=ghost` (unknown user) | `Admin 'ghost' does not exist.` exit 2. |
| Dates verified | `2024-03-12 → 2024-03-12 00:00:00`; `1735689600 → 2025-01-01 00:00:00`; `2025-11-04 09:33:12` kept verbatim. |
| Audit log | 3 `import.subnet` rows + 1 `import.run` summary with batch UUID and source path. |
| `var/log/error.log` | empty across all runs. |

## What's intentionally deferred

- `--update-existing` to overwrite already-existing rows from a source
  file. The plan flagged this as out of scope for v1.
- CSV format / column-based parsing.
- Reading from URL (e.g. `--url=https://…`).
- Writing per-IP `ip_overrides` from the import file. The current
  importer creates subnets only; IP-level data still flows through the
  web UI or a separate future loader.

## v1 closeout

With Stage 8 shipped, the v1 master plan is complete. The application
now covers every feature called out in the original spec, with the two
documented divergences (SQLite over MariaDB; hand-rolled IpMath).
Remaining work is v2:

- PowerDNS PTR cache + dry-run bulk clear.
- IPv6 schema activation + UI.
- CSV/JSON export (`/audit`, `/subnets`).
- Per-admin API tokens for read-only programmatic access.

See [`README.md`](README.md) for the up-to-date stage status table.
