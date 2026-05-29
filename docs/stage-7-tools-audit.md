# Stage 7 — IP tools + audit log viewer

> **Update 2026-05-29:** the five IP tools described below were **archived**
> (code in `archive/tools-v1/`); `/tools` now serves a placeholder. The audit
> log viewer is unaffected. See
> [post-v1-ui-session-polish.md §8](post-v1-ui-session-polish.md).

**Checkpoint:** "Five mini-tools (CIDR calc, IP-in-subnet, enclosing-subnet
lookup, overlap detector, split preview) all swap-in-place via HTMX with
no full reload. A `/audit` page filters the append-only log by admin,
entity, action, and date range, with per-row before/after JSON disclosure."

## What shipped

```
app/Controllers/ToolsController.php   index + 5 fragment endpoints
                                      (calc, contains, enclosing, overlap, split)
app/Controllers/AuditController.php   index + tableFragment with multi-filter query
app/views/tools/index.php             5 cards in a responsive grid
app/views/tools/_calc.php             metadata table on success
app/views/tools/_contains.php         inside/outside verdict + half-of-block detail
app/views/tools/_enclosing.php        DB lookup result; longest-prefix-match + full list
app/views/tools/_overlap.php          overlaps?, contains?, equal?, overlap range
app/views/tools/_split.php            child preview (cap 16 + "+N more")
app/views/audit/index.php             filter form + initial fragment
app/views/audit/_table.php            paginated rows with before/after collapsible JSON
public/css/app.css                    .tools-grid + <pre class="mono"> styling
app/routes.php                        + 7 routes (5 tools + 2 audit)
```

## Tool endpoints

All GET — these are pure computations on user input, so:
- URLs are bookmarkable
- No CSRF needed
- Browser back/forward and HTMX `hx-trigger="input changed"` debouncing both work

| Route | Purpose |
| --- | --- |
| `GET /tools` | full page with all 5 forms |
| `GET /tools/calc?cidr=…` | netmask / wildcard / total / usable / range |
| `GET /tools/contains?ip=…&cidr=…` | boolean + offset + half + is-network/broadcast flags |
| `GET /tools/enclosing?ip=…` | DB query for longest-prefix match + full list of containing subnets |
| `GET /tools/overlap?a=…&b=…` | boolean + relationship + overlap range |
| `GET /tools/split?cidr=…&target=…` | child preview (first 16 + truncation flag) |

The "find enclosing subnet" is the only tool that hits the DB; everything
else is pure `IpMath`.

## Audit endpoints

| Route | Purpose |
| --- | --- |
| `GET /audit` | full page (layout + filter form + initial fragment) |
| `GET /audit/_table` | fragment only — swapped into `#audit-results` by HTMX |

Filters (all combinable, all bound as prepared params):

| Param | Effect |
| --- | --- |
| `admin_id` | `a.admin_id = :admin_id` |
| `entity_type` | `a.entity_type = :entity_type` (any / subnet / ip / admin / auth / bulk / import) |
| `action_like` | `a.action LIKE '%…%'` (e.g. `split`, `bulk.subnet`, `auth`) |
| `from` / `to` | `a.ts >= 'YYYY-MM-DD 00:00:00'` / `… 23:59:59` |
| `page` | server-side, 100/page |

Order: `ORDER BY ts DESC, id DESC`. New events appear at the top.

## Decisions

- **Tools use GET, not POST.** Even though the plan said `POST /tools/calc`,
  GET fits better — calculations are idempotent, URLs are shareable, and
  `hx-trigger="input changed"` with `delay:250ms` debounces typing cleanly.
- **Live HTMX updates everywhere.** Each tool form fires
  `hx-get` on input change (with debounce) so results stream as the user
  types. No "Calculate" button needed.
- **The enclosing-subnet tool returns *all* containing rows** (longest
  first), not just the most specific. Useful to see nested supersets at a
  glance.
- **Audit before/after is rendered as collapsible `<details>` per row**, not
  always shown. Pretty-printed JSON via `json_encode(..., JSON_PRETTY_PRINT)`.
  Keeps the table dense; expand only what you need.
- **Date filters are inclusive day-boundaries.** `from=2026-05-28` →
  `>= 2026-05-28 00:00:00`. `to=2026-05-28` → `<= 2026-05-28 23:59:59`.
- **No "export to CSV" yet** — would be a nice-to-have, deferred to v2.
- **No streaming / live tail** — audit is rich enough to land in a
  pagination view; nobody asked for tail-style.

## Verification

| Test | Result |
| --- | --- |
| `GET /tools` | 200, 5 HTMX-wired forms in the page |
| `calc 10.0.0.0/24` | netmask 255.255.255.0, total 256, usable 254 |
| `calc 100.64.0.0/18` | netmask 255.255.192.0, total 16,384 |
| `calc /32` | total 1, usable 1 (RFC 3021 single-host) |
| `calc 10.0.0.5/24` (unaligned) | "Not a valid aligned IPv4 CIDR" |
| `contains 10.0.0.42 in /24` | "is inside" |
| `contains 10.99.0.42 in /24` | "is NOT inside" |
| `enclosing 10.0.2.42` | best = `10.0.2.0/25`, all = `10.0.2.0/25, 10.0.0.0/16` |
| `enclosing 8.8.8.8` | "is not inside any managed subnet" |
| `overlap /24 vs /25-inside` | "overlap" + "A fully contains B" |
| `overlap disjoint /24s` | "do not overlap" |
| `overlap /25 vs /26-inside` | "overlap" + "A fully contains B" |
| `split /24 → /26` | 4 children with correct CIDRs |
| `split target ≤ parent` | "Target prefix must be in (24, 32]" |
| `/audit` total | 7 (6 seeded + 1 from this session's login) ✓ |
| `/audit/_table?admin_id=2` (bob) | 3 rows |
| `/audit/_table?entity_type=subnet` | 3 rows |
| `/audit/_table?action_like=split` | 1 row |
| `/audit/_table?from=2099-01-01` | "no audit rows match your filters" |
| before/after JSON | 6 collapsible blocks (matches seeded rows) |
| `var/log/error.log` | empty |

## What's intentionally deferred

- CSV / JSON export from `/audit` → v2.
- "Show similar entries" jumplinks from a row to filter by its action/admin
  → polish stage if asked.
- Single-IP "jump to its page in the enclosing subnet's IP list" link from
  the tools page → Stage 8 or polish.
