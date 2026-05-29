# Subnetr

A small, self-hosted tool for tracking IPv4/IPv6 subnet allocations w/ PHP & SQLite.

Clone it, point a web server at `public/`, run
two CLI commands, and you have a working subnet inventory with an audit trail.

![Subnetr subnet list](docs/img/screenshot-subnets.png)

> If you want something
> one person can read end-to-end in an afternoon and run on a single box, this is
> for you.

## Features

If you want something one person can read end-to-end in an afternoon and run on a single box, this is for you.

- **Subnet inventory** — create, edit, split, and join IPv4 and IPv6 subnets at valid boundaries.
- **Bulk actions** — operate on many subnets at once.
- **Powerful live search and filtering** — quickly narrow results by subnet size, description, status, or IP range.
  - Search `/24 xyz` to show only `/24` subnets with `xyz` in the description.
  - Search `</24` to show only subnets smaller than `/24`.
- **Per-subnet statuses** — mark subnets as `available`, `assigned`, or `reserved`.
- **Admin web UI** — manage subnet inventory through a single-page interface.
- **Multiple admin users** — includes a separate page for managing admin users.
- **Hierarchical subnet view** — organize and browse subnets using a tree-style layout.
- **Per-IP detail** — optional sparse per-address overrides for status, assignment, notes, or other metadata without materializing every host row.
- **Audit log** — every administrative change is recorded and browsable.
- **Authentication** — Argon2id password hashing, sliding sessions, login rate limiting, and CSRF protection.
- **JSON API** — per-admin bearer tokens for integrations such as billing or provisioning systems. Tokens are read-only by default, with opt-in write access. See [`docs/api.md`](docs/api.md).
- **Optional PowerDNS integration** — when a subnet becomes available, a backend script can check PowerDNS via API and clear any stale PTR records.
- **Import tooling** — bulk-load an existing inventory, such as an IPplan export, from a simple text format.

## Tech stack

| | |
| --- | --- |
| Language | PHP 8.1+ (developed on 8.3) |
| Storage | SQLite 3 (WAL mode) — single file under `var/` |
| Frontend | Server-rendered PHP + [HTMX](https://htmx.org) 2.x (vendored) + ~120 lines of vanilla JS |
| Web server | Apache 2.4 (mod_rewrite) or any PHP-capable server |
| Dependencies | **None** to install — HTMX is vendored, everything else is the PHP standard library |

Why SQLite and zero dependencies? Subnetr targets single-host, small-team use.
The whole thing is meant to be auditable and low-ops. The SQL schema is plain
enough to port to MySQL/MariaDB if you outgrow SQLite.

## Requirements

- PHP 8.1+ with `pdo_sqlite`, `session`, and (for the optional PowerDNS feature) `curl`
- A web server that can serve PHP and rewrite to a front controller (Apache config provided)
- Write access to `var/` for the PHP process (the SQLite DB and logs live there)

## Quick start

```bash
# 1. Configuration
cp config/config.sample.php config/config.php
# (optional PowerDNS PTR cleanup)
cp config/powerdns.sample.php config/powerdns.php   # then edit api_url + api_key

# 2. Create the database and apply migrations
php bin/migrate.php

# 3. Create your first admin (interactive; password >= 12 chars)
php bin/create-admin.php

# 4. Serve it
#    - Production: point an Apache vhost at public/ (see deploy/)
#    - Local dev:  php -S 127.0.0.1:8080 -t public public/index.php
```

Then open the site and sign in. A full host-side runbook (DNS, TLS, vhost,
migrate, cutover) is in [`deploy/DEPLOY.md`](deploy/DEPLOY.md), and an example
Apache vhost is in [`deploy/subnetr.example.com.conf`](deploy/subnetr.example.com.conf).

### Importing existing data

Subnetr reads one record per line — `<cidr> <description...> <YYYY-MM-DD HH:MM:SS>`.
Two synthetic sample files (using RFC 5737 / RFC 3849 documentation ranges) are
included so you can try it immediately:

```bash
php bin/import-subnets.php data/sample-subnets.txt            # dry-run (default)
php bin/import-subnets.php --commit data/sample-subnets.txt   # write to the DB
```

## API

Subnetr exposes a small JSON API guarded by per-admin bearer tokens. Issue a
token with `php bin/create-api-token.php <username> [label] [--write]` and read
the full reference in [`docs/api.md`](docs/api.md).

## Project layout

```
app/          Core application (router, controllers, models, views)
bin/          CLI tools (migrate, create-admin, create-api-token, import, dns-ptr-cleanup)
config/       *.sample.php templates (copy to *.php locally — gitignored)
deploy/       Apache vhost + deployment runbook
docs/         API reference and a stage-by-stage development log
migrations/   SQL schema migrations (applied by bin/migrate.php)
public/       Document root (front controller, CSS, vendored HTMX, app.js)
tests/        Unit tests (run with: php tests/run.php)
var/          Runtime state — SQLite DB and logs (gitignored)
```

## Development

```bash
php tests/run.php   # IpMath / IpMath6 / ReverseDns unit suites
```

There is no build step. See [`CONTRIBUTING.md`](CONTRIBUTING.md) for setup and
conventions.

## License

MIT — see [`LICENSE`](LICENSE). Subnetr bundles [HTMX](https://htmx.org)
(BSD-2-Clause); see [`THIRD_PARTY_NOTICES.md`](THIRD_PARTY_NOTICES.md).
