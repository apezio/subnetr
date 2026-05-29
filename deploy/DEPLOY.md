# Deploy notes — subnetr.example.com

## One-time host setup

1. **DNS** — add `subnetr.example.com.  A  203.0.113.10`. (Any IP bound to the host
   works; vhosts are SNI. 203.0.113.10 was chosen because it's free.)

2. **TLS cert** — issue with certbot (this host already has `/etc/letsencrypt`):

       sudo certbot certonly --webroot \
           -w /var/www/subnetr/public \
           -d subnetr.example.com

   Then symlink (matches the pattern other vhosts on this box use):

       sudo ln -sf /etc/letsencrypt/live/subnetr.example.com/fullchain.pem \
                   /etc/pki/tls/certs/subnetr.example.com.crt
       sudo ln -sf /etc/letsencrypt/live/subnetr.example.com/privkey.pem \
                   /etc/pki/tls/private/subnetr.example.com.key

3. **vhost** — copy this directory's config into place and reload:

       sudo cp deploy/subnetr.example.com.conf /etc/httpd/conf.d/
       sudo httpd -t
       sudo systemctl reload httpd

4. **App config** — copy template and adjust if needed:

       cp config/config.sample.php config/config.php
       chmod 600 config/config.php

5. **SQLite DB** — created on first migration run. Make sure `var/` is owned
   by the php-fpm user so the web side can write to the DB and its WAL files:

       sudo chown -R apache:apache var/
       sudo chmod 750 var/
       php bin/migrate.php           # creates var/subnetr.db and applies all migrations

6. **Bootstrap first admin**:

       php bin/create-admin.php

7. **(Optional) Bulk-import existing subnets.** Format is one record per line:

       <cidr>  <description...>  <last_modified_date>

   Lines starting with `#` and blank lines are ignored. The description may
   contain spaces; the last 1 or 2 whitespace tokens are parsed as the date
   (`YYYY-MM-DD`, `YYYY-MM-DD HH:MM:SS`, RFC 3339, or 10-digit unix timestamp).
   The CIDR must be aligned (`10.0.0.5/24` is rejected).

   Default mode is **dry-run**; pass `--commit` to actually write:

       php bin/import-subnets.php  data/subnets.txt              # dry-run report
       php bin/import-subnets.php  --commit  data/subnets.txt    # transactional commit
       php bin/import-subnets.php  --commit  --continue-on-error  data/subnets.txt

   See `php bin/import-subnets.php --help` for full options.

8. **Smoke test**:

       curl -fsS https://subnetr.example.com/healthz   # → "ok"

## Cutover from existing IPplan

When you're ready to retire the IPplan vhost at `legacy.example.com`:

1. Export IPplan subnets to the import-script format (one line per row).
2. Run `php bin/import-subnets.php data/sample-subnets.txt` to dry-run and
   read the report. Fix any unaligned CIDRs / overlap conflicts at the
   source, re-export, re-run dry-run until clean.
3. Run with `--commit` once dry-run is clean.
4. Browse `https://subnetr.example.com/subnets` and spot-check a few entries
   against IPplan.
5. Optionally rewrite the IPplan vhost to redirect to `subnetr.example.com`:
   `RewriteRule ^(.*)$ https://subnetr.example.com$1 [R=301,L]`.

## Rollback

       sudo rm /etc/httpd/conf.d/subnetr.example.com.conf
       sudo systemctl reload httpd
       rm -f var/subnetr.db var/subnetr.db-wal var/subnetr.db-shm

## Backups

       sqlite3 var/subnetr.db ".backup '/path/to/subnetr.$(date +%F).db'"

(Using `.backup` instead of `cp` is safe even while the app is running, because it
takes an online consistent snapshot through SQLite's lock manager.)

## Local dev (PHP built-in server)

Apache + `.htaccess` handles routing correctly in production. The PHP
built-in server does NOT, by default — it 404s any URL with a dot in a
path segment (e.g. `/ips/100.64.0.5/edit`) before falling through to the
front controller. Always pass `public/index.php` as the **router script**
when running locally:

       php -S 127.0.0.1:18888 -t public/ public/index.php

`public/index.php` has a `PHP_SAPI === 'cli-server'` shim that serves real
static files directly so this works without further config.

## Notes

- HTMX is vendored at `public/js/htmx.min.js` (no CDN — CSP is `'self'`).
- `var/log/error.log` is the PHP error log; same `var/` permissions cover it.
- `config/config.php` and `var/subnetr.db*` are gitignored; never commit them.
- SQLite is in WAL mode (`PRAGMA journal_mode=WAL`); expect three files in
  `var/`: `subnetr.db`, `subnetr.db-wal`, `subnetr.db-shm`. All must be writable.
