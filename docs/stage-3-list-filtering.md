# Stage 3 — List page with HTMX filtering

**Checkpoint:** "Realtime search / filter / sort / pagination on `/subnets`
without full-page reloads. Selection state survives swaps; bulk bar is
visible but actions arrive in Stage 6."

## What shipped

```
app/Controllers/SubnetController.php
   + tableFragment()                returns just the swappable HTML
   + filterParams()                 normalizes q + prefix + status + sort + page
   + queryList()                    one indexed query path; whitelisted ORDER BY
   - PER_PAGE = 100
app/views/subnets/index.php          rewritten: filterbar form + #results + #bulkbar
app/views/subnets/_table.php         interpretation banner + sortable headers +
                                     row highlight + pagination links
app/routes.php                       + GET /subnets/_table
public/css/app.css                   filter bar, sort link styles, row highlight,
                                     sticky bulk bar, checkbox column
public/js/app.js                     selection Set that survives HTMX swaps,
                                     ck-all, per-row, drag-select, bulkbar count
```

## Endpoint shape

```
GET /subnets             full page (layout + filter form + initial fragment)
GET /subnets/_table      JUST the swappable fragment (no layout)
```

Both use the same `filterParams()` + `queryList()` path, so the SQL is
identical and the URL state is identical — only the wrapping differs.

## Query parameters

| Param | Behavior |
| --- | --- |
| `q` | Free-form. Dispatched (see below). |
| `prefix_op` | `eq` (default) / `le` / `ge` — combined with `prefix`. |
| `prefix` | Integer 0..32, optional. |
| `status` | `any` (default) / `available` / `assigned` / `reserved`. |
| `sort` | `cidr` (default), `size`, `description`, `status`, `modified`. Optional `-` prefix for descending. |
| `page` | 1-indexed; server-side. Clamped to `total_pages`. |

## `q` dispatch (deterministic, server-side)

1. Has a slash and parses as a valid aligned CIDR → **overlap query**
   (`start_addr <= q.end AND end_addr >= q.start`).
2. Has a slash and matches `^/N$` with N in 0..32 → **prefix-size shortcut**
   (sets `prefix=N, prefix_op=eq`).
3. Is a valid IPv4 address → **enclosing-subnet match** (`start_addr <= q
   AND end_addr >= q`). Longest-prefix match is also computed and that row
   is rendered with `class="highlight"`.
4. Else → `description LIKE '%q%' OR assignment LIKE '%q%'`.

A small banner above the table tells you how the query was interpreted.

## Sortable columns

`SORT_COLUMNS` whitelists the user-facing key → `ORDER BY` clause for
asc/desc. The hidden `sort` field is the source of truth; clicking a
header toggles asc↔desc and re-fires the HTMX request via the form. No
string concat from user input ever hits SQL.

`size` is sorted by `prefix` direction (asc on size = smaller blocks first
= `prefix DESC`; desc on size = biggest first = `prefix ASC`).

## Selection / bulk bar

- Selection lives in a `Set` in `app.js`. Row checkboxes, `ck-all`, and
  drag-select all funnel through it.
- After every `htmx:afterSwap`, the wiring re-attaches and the previously
  selected ids re-check themselves in the new DOM — so paging or
  re-filtering doesn't drop the selection.
- Sticky bottom `.bulkbar` shows `N selected`; "Clear selection" empties
  the Set and unticks rows. Actual actions arrive in Stage 6.

## HTMX wiring

```html
<form id="filters"
      hx-get="/subnets/_table"
      hx-target="#results"
      hx-push-url="true"
      hx-trigger="input changed delay:250ms from:input[type=search],
                  change from:select,
                  keyup[key=='Enter'] from:input[type=search]">
```
Sort headers and pager links carry their own `hx-get`/`hx-target` so they
can change `sort` and `page` independently of the form.

## Verification

Seed: 10 subnets covering `/12`, `/16` ×2, `/18`, `/24` ×4, `/25` ×2;
statuses mix of available/assigned/reserved.

| Query | Returned | Expectation |
| --- | --- | --- |
| `_table` (no filter) | 10 | all 10 |
| `q=engineering` | 1 | description LIKE |
| `q=customer` | 1 | assignment LIKE |
| `q=10.0.2.42` | 2 + highlight #4 | `10.0.0.0/16` and `10.0.2.0/25` both contain it; longest-prefix = `/25` |
| `q=10.0.0.0/16` | 5 | the /16 + 4 nested children |
| `prefix_op=ge prefix=24` | 6 | four /24s + two /25s |
| `prefix_op=le prefix=16` | 3 | two /16s + the /12 (the /18 is correctly excluded) |
| `status=assigned` | 5 | ✓ |
| `status=reserved` | 2 | ✓ |
| `q=/24` (size shortcut) | 4 | all /24s |
| `sort=-size` first row | `172.16.0.0/12` | biggest block first |
| `sort=cidr` first 3 | `10.0.0.0/16` → `10.0.0.0/24` → `10.0.1.0/24` | start_addr asc, prefix asc tiebreaker |

`var/log/error.log` empty on the full run.

## What's intentionally deferred

- Bulk actions themselves → Stage 6 (the *bar* exists; submit endpoint doesn't).
- Per-IP list inside a subnet → Stage 4.
