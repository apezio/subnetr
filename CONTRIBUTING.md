# Contributing to Subnetr

Thanks for your interest! Subnetr is deliberately small and dependency-free, and
contributions that keep it that way are very welcome.

## Development setup

No package manager, no build step. You need PHP 8.1+ with the `pdo_sqlite` and
`session` extensions (and `curl` if you touch the PowerDNS integration).

```bash
cp config/config.sample.php config/config.php
php bin/migrate.php            # creates var/subnetr.db and applies migrations
php bin/create-admin.php       # interactive; create a local admin
php -S 127.0.0.1:8080 -t public public/index.php
```

## Running the tests

```bash
php tests/run.php
```

This runs the `IpMath`, `IpMath6`, and `ReverseDns` suites (a tiny hand-rolled
runner — no PHPUnit needed). Please add or update tests when you change subnet
math or reverse-DNS behavior, and make sure the suite is green before opening a PR.

## Conventions

- **Zero runtime dependencies.** Don't add Composer/npm packages without a strong
  reason; the project's design goal is to stay readable and install-free. Vendored
  assets (like HTMX) must be self-hosted, never loaded from a CDN.
- **Match the surrounding style.** `declare(strict_types=1)`, typed signatures,
  the existing `App\` namespace and micro-router/controller patterns.
- **All DB access goes through the `App\Db` wrapper** (prepared statements only).
- **Record administrative changes in the audit log** where existing actions do.
- **Schema changes are migrations.** Add a numbered file under `migrations/`;
  never edit an already-released migration.
- **Keep secrets out of the repo.** Only `config/*.sample.php` is tracked; real
  `config/*.php`, the database, and logs are gitignored.

## Submitting changes

1. Fork and branch from the default branch.
2. Make your change with tests; run `php tests/run.php`.
3. Keep the diff focused and describe the motivation in the PR.
4. By contributing, you agree your contributions are licensed under the project's
   MIT license.

## Reporting security issues

Please report suspected vulnerabilities privately to the maintainer rather than
opening a public issue, so a fix can be prepared before disclosure.
