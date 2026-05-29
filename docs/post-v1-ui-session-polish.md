# Post-v1: UI polish, theming, long-lived sessions

Picks up after [post-v1-deploy-import-tree.md](post-v1-deploy-import-tree.md).
A batch of usability changes to the live app, plus a session-lifetime change
that touches host config. Asset versions after this work: **`app.css?v=20`,
`app.js?v=12`** (both cache-busted from `layout.php`).

## 1. Bucket header usage donut (tree view)

Each non-singleton bucket header (`tr.bucket-header` in
`app/views/subnets/_table.php`) shows a small donut + percentage describing how
much of the bucket's address space is **assigned**.

- The metric is **address-weighted, not row-count-weighted**: a `/24` counts far
  more than a `/29`. Computed in `SubnetController::groupByBucket()` which now
  sums two extra fields per bucket:
  - `ip_total` = Σ `(end_addr − start_addr + 1)` over the bucket's rows
  - `ip_assigned` = same sum but only over rows with `status === 'assigned'`
  - `flatBuckets()` (the search/filter path) sets both to `0` — its buckets are
    all singletons and render no header, so the donut never shows there.
- The view computes `$bktPct = round(ip_assigned / ip_total * 100)`.
- Markup: `<span class="bucket-usage"><span class="bucket-donut" style="--pct:N">`
  `<span class="bucket-pct">N%</span></span>`. The donut is a CSS
  `conic-gradient(var(--accent) calc(var(--pct)*1%), var(--border) 0)` masked
  into a ring with a `radial-gradient` mask — no SVG, no JS.

## 2. Singletons sorted to the bottom (tree view)

In `groupByBucket()` the final `usort` now orders **grouped buckets first**
(by start address), then **singletons** (loose subnets with no enclosing
supernet) after them, themselves in address order. Only affects the unfiltered
tree view; the filtered/flat path is untouched.

## 3. IP-usage summary moved next to the "Subnets" heading

Previously the IP-usage bar (`8,576 / 19,200 used (47%)`) rendered inside
`#results` (the htmx swap target), under the search box. It now lives in the
page heading row, to the right of `<h1>Subnets</h1>`.

The tricky part: the heading is in `index.php` (outside `#results`), but the
number must refresh on every filter/search swap. Solution = **htmx
out-of-band swap**:

- New shared partial `app/views/subnets/_usage.php` renders
  `<div id="ip-usage" class="ipusage" …>` and takes an `$oob` flag that adds
  `hx-swap-oob="true"`.
- `index.php` heading renders it inline (initial load): `View::fragment('subnets/_usage', ['result' => $result])`.
- `SubnetController::tableFragment()` (the htmx endpoint) renders the table
  fragment **and then** the usage partial with `'oob' => true`, so htmx swaps
  the heading copy out-of-band while the table goes into `#results`.

Result count `"1–71 of 71"` also appears top-left of the size-filter line
(`.result-count` span); the same `$countTxt` is reused in the bottom pager.

## 4. Light / dark theme toggle

- Default theme is **dark** (the original palette). A `:root[data-theme="light"]`
  block in `app.css` overrides the color custom properties for light mode.
- Toggle button `#theme-toggle` lives in the topbar `.who` group
  (`layout.php`); shows ☀ in dark mode, ☾ in light.
- Preference persists in `localStorage['subnetr-theme']` (`'light'` | `'dark'`).
- **No-flash**: an inline `<script>` in `<head>` (before the stylesheet) reads
  the stored value and sets `data-theme` on `<html>` before first paint.
- Click handler is in `app.js` (top of the IIFE); flips the attribute, persists,
  repaints the icon.

## 5. Stay-signed-in ~30 days (sliding)

Changed in `app/Session.php` + `config/config.php` + **host php.ini**.

- Config (`'session'`):
  - `cookie_seconds = 30*24*3600`
  - `idle_seconds   = 30*24*3600`  (sliding — `_last_seen` updates each request)
  - `absolute_seconds = 60*24*3600` (hard cap from login; security backstop)
- `Session::start()` now:
  - sets the session cookie `lifetime` to `cookie_seconds` (persistent cookie,
    survives browser restart) — was `0` (browser-session cookie);
  - **re-issues the cookie on every request** with a fresh `expires = now +
    cookie_seconds` so an active session keeps sliding forward (PHP doesn't
    refresh the cookie expiry on its own);
  - `ini_set('session.gc_maxlifetime', cookie_seconds)` so PHP's probabilistic
    GC won't reap a still-valid session file.
- **Host change**: `/etc/php.ini` `session.gc_maxlifetime` raised `604800` (7d)
  → `2592000` (30d) and `systemctl reload php-fpm`. There is **no
  phpsessionclean systemd timer** on this box, so cleanup is PHP's in-process
  probabilistic GC (driven by the runtime value above). Backup at
  `/etc/php.ini.bak-YYYYMMDD`. Sessions live in `/var/lib/php/session`
  (`session.save_path` set in `/etc/php-fpm.d/www.conf`), owned `apache`.

Verified: an authed request now returns
`Set-Cookie: subnetr_sid=…; Max-Age=2592000; secure; HttpOnly; SameSite=Strict`.

## 6. Inline description edit on the subnet detail page

The list page already had double-click-to-edit description cells
(`td.desc-edit`, handler delegated on `document` in `app.js`, POSTs to
`/subnets/{id}/description`). The detail page (`show.php`) now reuses it
**verbatim** — the Description `<td>` just gained
`class="desc-edit" data-id data-desc title="Double-click to edit"`. No JS/CSS
changes; the handler is global and `app.js` loads on every page via the layout.

## 7. Subnet detail "Network" card + copy usable IPs

The Network card on `show.php` shows network / broadcast / netmask / wildcard /
usable range / counts. Two changes modeled on `example.com/ip.php`:

- **Copy usable IPs button** (`#copy-usable`, class `.copy-ips`) on the Usable
  range row. Carries `data-first` / `data-last` (the range as **decimal
  integers**). The `app.js` handler builds the newline-separated list
  **client-side** (int → dotted-quad loop), so no big payload from the server.
  Guards: confirms above 65,536 addresses, refuses above ~1,048,576 (would
  freeze the tab). Reuses the existing `copyTextToClipboard()` helper. IPv4 only.
- **Usable range excludes network, gateway, and broadcast.** Per the
  example.com convention the first host (`.1`) is the gateway and is reserved.
  In `SubnetController::computeInfo()` for `prefix ≤ 30`:
  - `usable_range` = `network+2 … broadcast−1` (e.g. a `/29` shows `.2 – .6`)
  - `usable` count = `blockSize − 3` (network + gateway + broadcast removed; a
    `/29` shows `5`)
  - `/31` and `/32` are unchanged (no reserved addresses; whole block usable).
  - This is **only** on the subnet detail view. (The generic Subnet Calculator
    that used the textbook definition lived under `/tools`, now archived — see §8.)

## 8. IP tools archived → placeholder

The user didn't need the IP tools, so the whole `/tools` suite (CIDR
calculator, is-IP-in-subnet, find-enclosing, overlap detector, split preview)
was **archived**, not deleted:

- Original code moved to `archive/tools-v1/` (`ToolsController.php` +
  `views-tools/`), which sits outside the `public/` docroot so it isn't served.
  Restore steps are in `archive/tools-v1/README.md`.
- `app/Controllers/ToolsController.php` is now a stub whose `index()` renders
  `tools/index` — a rebuilt grid that keeps the five familiar card titles but
  shows an inert **ARCHIVED** pill in each instead of a form (no htmx, no
  endpoints). Styled by `.card.tool-archived` + `.tool-archived-tag` in
  `app.css`. The `Tools` nav link is kept.
- The five `/tools/*` sub-routes were removed from `app/routes.php`; only
  `GET /tools` remains. The sub-paths now 404.
- `IpMath` is untouched (the real subnet pages still use it).

## Gotchas worth remembering

- **Editing `config/config.php` resets its perms.** The editor writes it back as
  `apex:apex` mode `640`, which php-fpm (runs as `apache`) cannot read → site
  500s with `Failed to open stream: Permission denied` in
  `/var/log/php-fpm/www-error.log`. Fix: `sudo chgrp apache config/config.php`.
  (Same note as the deploy doc step 5; easy to re-trip.)
- **App runs via php-fpm, not mod_php.** On AlmaLinux 9 mod_php is gone; php-fpm
  is the supported SAPI (pool `www`, `/etc/php-fpm.d/www.conf`). `php -S` is
  dev-only. Reload after php.ini changes with `systemctl reload php-fpm`.
- **Authenticated screenshots**: see the standing note about minting a session
  in `/var/lib/php/session` and driving headless chromium.
