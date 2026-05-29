# Stage 4 — IP list view + per-IP edits

**Checkpoint:** "Open a /18 and edit IP .42 without timing out. Edits write
to a sparse `ip_overrides` table; reset removes the row. Deleting a subnet
cascades the in-range overrides in one transaction."

## What shipped

```
migrations/003_stage4_ip_overrides.sql     sparse per-IP table (PK = ip, indexes on status + modified_at)
app/Controllers/IpController.php           editForm / update / delete (reset)
app/Controllers/SubnetController.php       + ipsFragment()
                                           + computeInfo() extracted
                                           + loadIpsPage() synthesizes defaults
                                           + delete() now cascades in a transaction
app/views/subnets/show.php                 rewritten: two-col cards + IP list panel below
app/views/subnets/_ips.php                 swappable IP list fragment with pager
app/views/ips/edit.php                     per-IP edit form (save + reset + cancel)
app/routes.php                             + GET /subnets/{id}/_ips
                                           + GET /ips/{ip}/edit
                                           + POST /ips/{ip}
                                           + POST /ips/{ip}/delete
public/css/app.css                         .two-col grid, tr.muted-row for synthesized rows
public/index.php                           dev-server router-mode shim (see below)
```

## Sparse storage strategy

A /18 has 16,384 addresses. We do **not** materialize rows for the unset
majority. `ip_overrides` only stores IPs whose data differs from
`(available, '', '')`. Showing a page of 256 IPs:

```sql
SELECT o.ip, o.status, o.assignment, o.notes, o.modified_at,
       a.display_name, a.username
FROM ip_overrides o
LEFT JOIN admins a ON a.id = o.modified_by
WHERE o.ip BETWEEN :page_start AND :page_end
ORDER BY o.ip ASC
```

PHP iterates `page_start..page_end` and merges in any rows that came back;
missing IPs render as default. **Hard upper bound: 256 DB rows + 256 PHP
iterations per page request, regardless of subnet size.**

Reset = `DELETE FROM ip_overrides WHERE ip = :ip`. That keeps the table
truly sparse over time.

## Cascade on subnet delete

`SubnetController::delete` now wraps the cascade in a single transaction:

```
BEGIN
  DELETE FROM ip_overrides WHERE ip BETWEEN :s AND :e
  DELETE FROM subnets WHERE id = :id
COMMIT
```

The audit summary records the count: `"Deleted 100.64.0.0/18 (cascaded 3
per-IP records)"`. Plan §14 originally called for a checkbox prompt; we
chose "always cascade + show the count in the confirm dialog" instead.
Stage 6 can refactor delete UX into the typed-name bulk-action shape if a
keep-the-overrides option becomes useful.

## Mid-stage gotcha: PHP built-in dev server and dotted path segments

When I first ran the verification, `/ips/100.64.0.5/edit` returned the
**PHP dev server's** built-in 404 — not ours — with
`GET /ips/100.64.0.5/edit - No such file or directory` in the server log.
This is a long-standing PHP quirk: when run as `php -S host:port -t public/`
without a router script, the built-in server treats URL segments
containing dots as static-file lookups and short-circuits with its own 404
before the front controller sees the request.

Apache + our `.htaccess` doesn't have this problem — the rewrite rule
forwards every non-file request to `index.php`.

The fix is in `public/index.php`: a `PHP_SAPI === 'cli-server'` early-return
that lets the dev server serve real files in `public/` but otherwise falls
through to the front controller. Run dev with the file as a router:

```
php -S 127.0.0.1:18888 -t public/ public/index.php
```

## Decisions

- **No FK from `ip_overrides.ip` back to `subnets.id`** — IPs belong to the
  *current* enclosing subnet, looked up by longest-prefix match. Split and
  join (Stage 5) and overlap rebuilds don't have to rewrite overrides.
- **PTR column is reserved but inert in v1.** `ptr_cache` + `ptr_cached_at`
  exist; the view doesn't render them. PowerDNS lands in v2 (Stage 9+).
- **`/ips/{ip}` URLs use dotted-quad**, not the uint32 form. Cleaner to
  bookmark and read; the router placeholder `[^/]+` handles dots without
  issue.
- **Per-IP edit is a separate page**, not an inline HTMX modal. The
  template is dirt simple and the back URL preserves the page number.
- **Reset is a second submit button on the edit form**, not a row-level
  action. It only renders when an override exists.

## Verification

Seed: 1 subnet `100.64.0.0/18` (16,384 IPs / 64 pages), 3 pre-seeded
overrides at 100.64.0.5, 100.64.0.42, 100.64.50.100.

| Test | Result |
| --- | --- |
| `GET /subnets/1?page=1` | 200, 256 IP rows, "Showing IPs #1–256 of 16,384 (page 1 / 64)" |
| `GET /subnets/1?page=64` | last page renders correctly |
| `GET /subnets/1?page=10000` | clamps to page 64 |
| `GET /subnets/1/_ips?page=2` | fragment with 256 rows, first IP `100.64.1.0`, no `<head>` |
| `GET /ips/100.64.0.5/edit` (override) | 200, prefilled `status=assigned`, notes shown, Reset button visible |
| `GET /ips/100.64.0.100/edit` (no override) | 200, "No per-IP record" notice, no Reset button |
| `POST /ips/100.64.0.100` (create) | 302 → `/subnets/1?page=1`; DB has `(reserved, router-1, upstream gw)` |
| `POST /ips/100.64.0.100` (update) | 302; DB now `(assigned, router-1 (renamed), …)` |
| `POST /ips/100.64.0.100/delete` (reset) | 302; row deleted |
| `GET /ips/100.64.99.1/edit` (outside any subnet) | 404 |
| `GET /ips/bogus/edit` | 404 |
| `POST /subnets/1/delete` (with 3 overrides) | 302; both tables empty; audit row: `subnet.delete  100.64.0.0/18  Deleted 100.64.0.0/18 (cascaded 3 per-IP records)` |
| `var/log/error.log` | empty |

Audit chain on the run:
```
auth.login.success     alice
ip.create              100.64.0.100   Created override for 100.64.0.100
ip.update              100.64.0.100   Updated 100.64.0.100
ip.reset               100.64.0.100   Reset 100.64.0.100 to default
subnet.delete          100.64.0.0/18  Deleted 100.64.0.0/18 (cascaded 3 per-IP records)
```

## What's intentionally deferred

- PTR column population → v2 (PowerDNS).
- Split / Join → Stage 5.
- Bulk per-IP actions (set status across a range, clear notes, etc.) →
  Stage 6 if useful.
- "Jump to IP" input that resolves to the right page → maybe Stage 7
  (tools); skipped here to keep the page lean.
