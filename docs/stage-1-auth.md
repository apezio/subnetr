# Stage 1 — Auth + admins + audit log

**Checkpoint:** "Login works and is recorded." Named admins can sign in, the
session is hardened, every auth and admin mutation lands in `audit_log`.

## What shipped

```
migrations/001_stage1_auth_and_audit.sql   admins + audit_log + login_attempts
bin/migrate.php                            tiny SQL runner (idempotent, transactional)
bin/create-admin.php                       interactive CLI to seed the first admin
config/config.sample.php                   template — db path, session config, login limits
app/Config.php                             reads config/config.php once, caches
app/Db.php                                 PDO singleton, WAL pragmas, now()/nowSec() helpers
app/Session.php                            cookie hardening, idle + absolute timeouts, CSRF
app/Auth.php                               current()/requireLogin()/currentId()
app/AuditLog.php                           append-only writer
app/Controllers/AuthController.php         loginForm / loginSubmit / logout
app/Controllers/AdminController.php        index / create / update / disable
app/views/login.php                        bare card, no layout
app/views/admins/index.php                 list + add + per-row edit/disable
```

## Major mid-stage decision: SQLite, not MariaDB

Original plan called for MariaDB. While bootstrapping I noticed MariaDB on
this box is `inactive`. Combined with: 1–2 admins, single host, low write
concurrency, the data shape is small, and PHP ships `pdo_sqlite` — we flipped
to SQLite.

### What that changed
- `migrations/000_bootstrap.sql` and `099_audit_log_harden.sql` deleted —
  no DB user, no per-table grant story.
- `Db.php` opens `sqlite:var/subnetr.db` with `journal_mode=WAL`,
  `synchronous=NORMAL`, `foreign_keys=ON`, `busy_timeout=5000`.
- All `NOW()` / `INTERVAL X SECOND` callsites bind PHP-generated timestamps
  (`Db::now()`, `Db::nowSec()`, `gmdate(..., time()-$window)`). The SQL is
  dialect-agnostic now.
- `bin/migrate.php` runs `migrations/*.sql` in name order, tracks applied
  ones in a `schema_migrations` table, is fully idempotent.
- `deploy/DEPLOY.md` swapped the MariaDB section for `chown apache:apache
  var/ && php bin/migrate.php`. Includes `sqlite3 .backup` example for
  safe online backups.

### Trade-off accepted
- The "REVOKE UPDATE,DELETE ON audit_log" defense-in-depth goes away (no DB
  users in SQLite). Compensated by file permissions + app discipline. For an
  internal admin tool behind HTTPS + named-account auth, that's acceptable.

## Security baseline

- argon2id via `password_hash(... PASSWORD_ARGON2ID)`; rehash on login when
  `password_needs_rehash` says so.
- Session cookie: `HttpOnly`, `Secure` (when HTTPS), `SameSite=Strict`, name
  `subnetr_sid`, regenerated on login.
- Idle timeout 8h, absolute timeout 24h — enforced on every request.
- CSRF: 32-byte token per session, `hash_equals()` compare, required on
  every POST (form field `csrf` or header `X-CSRF-Token`).
- Login rate-limit: 5 failures per IP per 15 min and per username per 15 min,
  enforced via `login_attempts` table.
- IP recorded as `inet_pton` packed bytes (BLOB), so v4 and v6 share storage.
- Audit row written on every: login success, login fail, login throttled,
  logout, admin create/update/disable/enable. Includes before/after JSON
  where meaningful.

## Verification (end-to-end against real SQLite)

```
$ php bin/migrate.php                     # applying 001_…sql ... ok
$ php bin/migrate.php                     # Nothing to do.
$ <seed admin via one-liner>
$ <start dev server>
$ <GET /login captures CSRF + cookie>
$ <POST /login with creds>                # 302 → next
$ <GET /admins>                           # 200, admin row rendered
$ <POST /logout>                          # 302 → /login
$ <GET /admins after logout>              # 302 → /login?next=%2Fadmins
$ <inspect audit_log>
  #1 admin.create        alice  seeded for test
  #2 auth.login.success  alice  Login from 127.0.0.1
  #3 auth.logout         alice  Logout
```

All assertions green; `var/log/error.log` empty.

## Rollback

```
rm -f var/subnetr.db var/subnetr.db-wal var/subnetr.db-shm
```
(Then re-run `bin/migrate.php` to get back to a clean state.)
