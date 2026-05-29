# Stage 0 — Scaffolding

**Checkpoint:** "Hello world over HTTPS." `/healthz` returns 200; unknown
routes return 404; the project skeleton, vhost, and front controller exist.

## What shipped

```
public/
  index.php         front controller (defines APP_ROOT, includes bootstrap, dispatches)
  .htaccess         pretty-URL rewrite to index.php
  css/app.css       dark UI baseline
  js/app.js         small UX helpers placeholder
  js/htmx.min.js    vendored, 50.9 KB
app/
  bootstrap.php     autoloader, error handler, error_log path
  Router.php        ~50-line GET/POST router with {id} placeholders
  View.php          render/fragment/e() escape helper
  routes.php        route table (Stage 0 adds /healthz, /, /subnets placeholder)
  views/
    layout.php      topbar + main content with logged-in display
    placeholder.php stub used by stages that don't have their own view yet
bin/                empty (populated in Stage 1)
config/             empty (populated in Stage 1)
migrations/         empty (populated in Stage 1)
tests/              empty (populated in Stage 2)
deploy/
  subnetr.example.com.conf  Apache vhost (HTTPS, CSP, security headers)
  DEPLOY.md             host-side runbook
var/log/.gitkeep
.gitignore
```

## Decisions

- **No framework.** A ~50-line router covers ~20 endpoints; nothing else
  needs help we'd take a Composer dep for.
- **HTMX vendored, not CDN.** The CSP is `script-src 'self'` so the file
  lives in `public/js/`.
- **vhost is staged in `deploy/`, not directly written to
  `/etc/httpd/conf.d/`.** That directory is root-owned; the doc tells the
  operator to `sudo cp` it once the DNS + cert are in place.
- **PHP errors log to `var/log/error.log`**, not stderr. `display_errors`
  off, custom 500 page.

## Notable mid-stage fix

`Router::get(callable $h)` — the `callable` type hint triggered autoload
during route *registration*, which failed because the Stage 1 controllers
didn't exist yet. Relaxed to `callable|array` at registration and verified
with `is_callable()` at dispatch time. Routes can now be declared up front
even when their handlers haven't been built.

## Verification

```
$ php -S 127.0.0.1:18888 -t public/ &
$ curl -i /healthz                       # 200 "ok"
$ curl -o /dev/null -w "%{http_code}\n" / # 200 (placeholder home)
$ curl -o /dev/null -w "%{http_code}\n" /nope # 404
```

## Host-side rollback

```
sudo rm /etc/httpd/conf.d/subnetr.example.com.conf
sudo systemctl reload httpd
rm -rf /var/www/subnetr
```
