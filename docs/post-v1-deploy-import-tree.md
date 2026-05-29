# Post-v1: live deploy, IPplan import, tree view

Picks up where the stage-0–8 docs leave off. v1 is shipped; this file
covers the live cutover to `subnetr.example.com` and post-cutover polish.

## 1. Live deploy

DNS for `subnetr.example.com → 203.0.113.10` was already in place. Other steps
done on host (all required `sudo`):

1. **HTTP-only vhost first** (so Let's Encrypt can answer the HTTP-01
   challenge). Staged at `/tmp/verify-subnetr/subnetr.example.com.http-only.conf`,
   copied to `/etc/httpd/conf.d/`, `httpd -t`, `systemctl reload httpd`.
2. **Cert** —
   `sudo certbot certonly --webroot -w /var/www/subnetr/public -d subnetr.example.com`
   (non-interactive, agreed TOS, contact `admin@example.com`). Valid
   until **2026-08-26**; auto-renews via systemd timer that came with the
   package.
3. **Cert symlinks** to match the project's vhost expectations:
   `/etc/pki/tls/certs/subnetr.example.com.crt → /etc/letsencrypt/live/subnetr.example.com/fullchain.pem`
   and the corresponding key.
4. **Full HTTPS vhost** — copied from `deploy/subnetr.example.com.conf`.
   Mid-stage fix during this step: Apache rejected the inline
   `<Directory /path>     Require all denied </Directory>` form on one
   line. Expanded to multi-line blocks; that fix is now in the staged
   `deploy/subnetr.example.com.conf`.
5. **Filesystem permissions**:
   - `sudo chown -R apache:apache var/` + `chmod 750` so php-fpm can
     read/write the SQLite db + WAL files + error log.
   - `sudo chgrp apache config/config.php` + `chmod 640` so the app user
     can read secrets while leaving `apex` as the editor.
6. **Migrate** as the apache user so the resulting `subnetr.db` is
   apache-owned: `sudo -u apache php bin/migrate.php`. Applied
   001+002+003.
7. **First admin** — interactive: `sudo -u apache php bin/create-admin.php`.
   The user created `admin` (the reserved auto-created `importer`
   admin from the import step is `is_active=0` and can't log in).

End state:

- `https://subnetr.example.com/healthz` → `200 ok`
- `http://subnetr.example.com/…` → 301 to https
- Strict HSTS + CSP `script-src 'self'` etc. (see vhost for full list)
- `var/` owned by `apache:apache`; only the app user writes the db.

## 2. IPplan import — 300 IPv4 subnets

Source: live MySQL DB at `mysql.example.com:3306`, schema `ipplanv6`, table
`base`. Connection creds were in IPplan's existing `config.php`. 429
rows total in `base`; 129 are IPv6 (excluded by `WHERE baseaddr NOT LIKE
'%:%'`); **300 IPv4 rows imported**.

### Extraction

```sql
SELECT CONCAT(
         baseaddr, '/', subnetsize, '  ',
         IF(descrip = '', '(no description)', descrip), '  ',
         lastmod
       )
FROM base
WHERE baseaddr NOT LIKE '%:%'
ORDER BY INET_ATON(baseaddr), subnetsize
```

Written to `data/sample-subnets.txt` (mode 640, owned `apex:apache`).
That file is preserved on the host as the source-of-record for the
import.

### Why it Just Worked

The IPplan `base` table is **flat** — no parent/child rows for the same
range — so the v1 importer's strict overlap rejection never fired. 0
errors, 0 skip-existing on the dry-run.

### Post-import status flip

IPplan encodes "assigned" implicitly via non-`free` descriptions. Right
after the import committed, a one-shot SQL pass set `status=assigned` on
every row whose description did **not** start with `free` and was not
the placeholder `(no description)`:

```
170 flipped → assigned
130 remained → available  (the "free pool")
```

The flip wrote per-row audit entries (`bulk.subnet.status.row`) plus one
batch summary keyed by a generated UUID. Two important audit batch UUIDs
to know about for rollback:

| Audit batch | What it covers |
|---|---|
| `import.run 2e0ead458ed6e42a` | the 300 inserts |
| `bulk.subnet.status 69641acbb7866ae9` | the 170 → assigned flip |

To roll back: `SELECT entity_ref FROM audit_log WHERE after_json LIKE '%2e0ead458ed6e42a%'` gives the CIDRs to bulk-delete via UI or SQL.

## 2b. IPplan import — 129 IPv6 subnets (2026-05-29)

The v1 cutover deliberately excluded the 129 IPv6 rows (`baseaddr LIKE '%:%'`).
After IPv6 support shipped (migration `005_stage6_ipv6.sql`), those rows were
imported the same way. The importer (`bin/import-subnets.php`) was made
family-aware: it now parses via `IpMath::parseCidrAny()` and branches the
existence/overlap/insert on `family` (v6 rows store `start_v6`/`end_v6` BLOBs with
`start_addr`/`end_addr` at the 0 sentinel).

### Extraction

This MySQL is older and lacks `INET6_ATON`, so ordering is lexical (import order
doesn't affect correctness — the tree view sorts by `start_v6`):

```sql
SELECT CONCAT(baseaddr,'/',subnetsize,'  ',
             IF(descrip='','(no description)',descrip),'  ', lastmod)
FROM base WHERE baseaddr LIKE '%:%'
ORDER BY baseaddr, subnetsize
```

Written to `data/sample-subnets-v6.txt` (source-of-record). All 129 parsed clean:
aligned v6 CIDRs (prefixes /34–/76), 0 errors, 0 skip-existing — the `base` table
is flat, same as v4.

### Status flip

Same convention as v4 (assigned encoded by non-`free` descriptions). Status-only
update (imported `lastmod` preserved):

```
112 flipped → assigned
 17 remained → available  (the "free pool")
```

### Audit batch UUIDs (for rollback)

| Audit batch | What it covers |
|---|---|
| `import.run 79c384222119c04a` | the 129 v6 inserts |
| `bulk.subnet.status bd7cbe2f0983c43f` | the 112 → assigned flip |

A pre-import snapshot was taken with `VACUUM INTO` to
`var/subnetr.db.bak-20260529-043215` before applying migration 005.

## 3. Subnet display — tree view (current shape)

The subnet list page used to be a flat sortable table. After cutover, the
user asked for a way to see hierarchy at a glance. We tried two designs:

### What we tried first: colored CIDR cells (abandoned)

Each /20 got a stable hue from a CRC32 hash; depth within the /20
mapped to lightness. Result was noisy and hard to scan, especially with
300 rows on screen. **Scrapped.** No code remnants — the
`rowColor`/`bucket-cell` blocks were removed from `_table.php` and
`app.css`. (The CSS file's cache-bust ticked to `?v=3` here.)

### What shipped: indented tree with collapsible groups

Each "natural supernet" gets a header row; its rows render indented
underneath. Collapse state persists in `localStorage` per browser.

**Bucket algorithm** lives in
`SubnetController::groupByBucket() + minAlignedSupernet()`:

1. Cluster every row by its enclosing **/20** (the cap — *"/20 is the
   largest possible nest"* per the spec).
2. Within each /20 cluster, the bucket = the **smallest aligned
   supernet that actually covers every row in the cluster**. Found via
   `xor = min_start ^ max_end`, highest set bit B → prefix = `32 - (B+1)`,
   start = `min_start & netmask(prefix)`. So a handful of /27s + /28s +
   /29s that all live within `23.179.96.0–23.179.96.255` get a `/24`
   header, not a `/20` header. A cluster spanning all 16 /24s of a /20
   keeps its `/20` header.
3. **Singleton suppression**: if a cluster is one row whose bucket
   *exactly equals* that row, the header is skipped and the row renders
   at top level (so we don't show "▼ 10.9.8.0/24 · 1 subnet" with the
   row indented below itself).

**View structure** (`_table.php`):

```
<tr.bucket-header data-bucket="…">  (when non-singleton)
  [bucket-ck checkbox]  [▼ toggle]  <code>10.1.1.0/24</code>  · 3 subnets · 3 assigned
<tr.bucket-child data-parent="…">  (indented; one per row)
  [row checkbox]  [10.1.1.0/26]  64  ipv6  assigned  …
<tr.bucket-solo>  (used instead of header+child when bucket is a singleton)
```

All in **one `<tbody>`** so the existing drag-select logic (which iterates
`tBodies[0].rows`) keeps working.

**CSS** (`public/css/app.css`):

- `tr.bucket-header` — panel-bg, top border, no hover tint.
- `.bucket-toggle` — invisible button that's just the ▼/▶ glyph.
- `.bucket-cidr` — pill-style code block.
- `tr.bucket-child td.indent` — `padding-left: 2.6rem` with a
  `::before` left line at `1.4rem` for the tree-connector look.
- `tr.bucket-child[hidden]` — display none, used by the collapse logic.

**JS** (`public/js/app.js`):

- `BUCKET_KEY = 'subnetr-bucket-collapsed-v1'` in localStorage. Value is
  `{ "10-1-1-0-24": true, … }` — only collapsed buckets are stored.
- Click on `.bucket-toggle` flips the boolean, persists, re-applies.
- `applyBucketState()` runs at initial load AND after every
  `htmx:afterSwap` (because filter/sort swaps re-render the table).
- `.bucket-ck` (header-row checkbox) selects every child under that
  bucket and feeds them into the same `selected` Set the bulkbar reads.

## 4. Visual verification harness

Browser-driven verification on this host requires Chromium + a CDP
client. The script is at `/tmp/verify-subnetr/drive.py` — pure stdlib,
hand-rolled WebSocket client, ~150 LOC. Recipe to re-use:

```bash
# 1. Seed a throwaway admin
sudo -u apache php -r '
define("APP_ROOT","/var/www/subnetr");
require APP_ROOT."/app/bootstrap.php";
$h = password_hash("verify-temp-password", PASSWORD_ARGON2ID);
App\Db::exec("INSERT INTO admins (username,password_hash,display_name,is_active,created_at) VALUES (\"verify\",:h,\"Verify\",1,:t)",["h"=>$h,"t"=>App\Db::now()]);'

# 2. Drive Chromium + capture screenshots
#    (see /tmp/verify-subnetr/drive.py for the helpers; recent screenshots
#    were taken with bespoke one-shot drivers calling those helpers)

# 3. Clean up
sudo -u apache php -r '
define("APP_ROOT","/var/www/subnetr");
require APP_ROOT."/app/bootstrap.php";
App\Db::exec("DELETE FROM admins WHERE username = \"verify\"");'
```

Chromium binary lives at `/usr/lib64/chromium-browser/chromium-browser`
(not in `PATH`). The driver passes `--ignore-certificate-errors` for
defense in depth, but the real LE cert is trusted, so it's a no-op.

## 5. Known display issues / known good shape

- ✅ Bucket headers correctly use smallest covering supernet (e.g.
  `23.179.96.0/24`, not `/20`).
- ✅ Singleton buckets render as a single row (no redundant header).
- ✅ Status breakdown in header reflects only the rows in the bucket
  (after filters).
- ✅ Bucket checkbox selects all child rows.
- ✅ Collapsed state survives filter/sort swaps + page reloads.
- ❓ Not yet verified by hand: how the tree looks with **deep
  filter** (e.g. `q=10.0.0.42`) where only one row matches — bucket
  should appear with that single child highlighted.
- ❓ Pagination still 100 rows per page. A bucket that straddles two
  pages will have its header on page 1 and trailing children on
  page 2 with no header at the top of page 2. Cosmetic only; the
  query is correct.
- ❓ Sort by anything other than CIDR doesn't break the tree
  structure, but children inside each bucket are sorted by the chosen
  key — buckets themselves are still ordered by start address.

## 6. What's intentionally not done

- The `colored-cell` design from the abandoned first try — no code
  left, no rollback path needed.
- Cross-/20 merging (e.g., a /18 bucket containing two /20 worths of
  rows). The user explicitly capped at /20.
- Drag-select inside a bucket auto-expanding adjacent collapsed
  buckets — drag works only over visible rows.
- Server-side persistence of collapse state. Per-browser via
  localStorage was deliberately chosen.
