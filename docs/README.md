# Subnetr dev log

Stage-by-stage record of what's been built, what was decided, and how it was
verified. Each stage file captures the design intent and the verification for
that increment.

## Stages

| Stage | Status | Doc |
| --- | --- | --- |
| 0 — Scaffolding | shipped | [stage-0-scaffolding.md](stage-0-scaffolding.md) |
| 1 — Auth + admins + audit log | shipped | [stage-1-auth.md](stage-1-auth.md) |
| 2 — Subnet CRUD | shipped | [stage-2-subnet-crud.md](stage-2-subnet-crud.md) |
| 3 — List page with HTMX filtering | shipped | [stage-3-list-filtering.md](stage-3-list-filtering.md) |
| 4 — IP list view + per-IP edits | shipped | [stage-4-ip-list.md](stage-4-ip-list.md) |
| 5 — Split & Join | shipped | [stage-5-split-join.md](stage-5-split-join.md) |
| 6 — Bulk actions | shipped | [stage-6-bulk.md](stage-6-bulk.md) |
| 7 — IP tools + audit log viewer | shipped | [stage-7-tools-audit.md](stage-7-tools-audit.md) |
| 8 — Import script + cutover | shipped | [stage-8-import-cutover.md](stage-8-import-cutover.md) |

**v1 is complete and deployed live.** Subsequent work:

| Post-v1 | Status | Doc |
| --- | --- | --- |
| Live cutover + IPplan import + subnet tree-view | shipped | [post-v1-deploy-import-tree.md](post-v1-deploy-import-tree.md) |
| UI polish (usage donut, theme toggle), long-lived sessions, subnet-detail copy/edit, IP tools archived | shipped | [post-v1-ui-session-polish.md](post-v1-ui-session-polish.md) |

Remaining v2:

| v2 stage | Status |
| --- | --- |
| 9 — PowerDNS PTR cleanup for freed subnets (hourly queue + dry-run) | shipped — [stage-9-ptr-cleanup.md](stage-9-ptr-cleanup.md) |
| 10 — IPv6 activation (schema stubs already exist) | not started |
| 11 — CSV / JSON export from /audit and /subnets | not started |
| 12 — Per-admin API tokens (read-only default; opt-in `can_write` for the subnet description, used by WHMCS) — spec: [api.md](api.md) | shipped |

## Live state (as of 2026-05-29)

- App is live at **https://subnetr.example.com/**
- `var/subnetr.db` owned by `apache:apache`, mode 750 var/
- 300 IPv4 subnets imported from `mysql.example.com:ipplanv6.base` (170
  assigned + 130 available)
- Real admin: `admin`; reserved admin: `importer` (is_active=0,
  cannot log in)
- TLS: LE cert valid through 2026-08-26, auto-renews

## Decisions that diverged from the original plan

- **SQLite instead of MariaDB.** Lower-ops fit for a single-host, 1–2-admin
  app; MariaDB on this box was inactive anyway. Schema is portable enough that
  flipping back is mechanical. Documented in
  [stage-1-auth.md](stage-1-auth.md).
- **Kept hand-rolled `IpMath`** instead of pulling `mlocati/ip-lib` or similar.
  Zero-deps stays the design vibe; v4 math is ~100 lines and 40/40 tested. If
  v6 lands, we'll reconsider — that's where v6 range arithmetic gets painful.

## Stack snapshot

- PHP 8.3 (mod_proxy_fcgi + php-fpm via existing `/etc/httpd/conf.d/php.conf`)
- SQLite + WAL, file lives at `var/subnetr.db`
- HTMX 2.x vendored at `public/js/htmx.min.js` (~51KB)
- ~120 lines of hand-rolled vanilla JS in `public/js/app.js`
- Apache vhost at `https://subnetr.example.com/` (IP `203.0.113.10`)
- No Composer, no Node, no build step

## Deploy workflow

See [`../deploy/DEPLOY.md`](../deploy/DEPLOY.md) for the host-side runbook
(DNS, TLS cert, vhost copy, migrate, create-admin).
