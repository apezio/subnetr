# Stage 6 — Bulk actions

**Checkpoint:** "Multi-select rows on `/subnets`, pick an action, see the
result swap in place. Bulk delete requires a typed phrase; every mutation
writes per-row + batch audit log entries; stale-id selections are rejected
atomically rather than partially applied."

## What shipped

```
app/Controllers/SubnetController.php   + bulk() + bulkResponse()
                                       (status / description / assignment / delete)
app/routes.php                         + POST /subnets/_bulk
app/views/subnets/index.php            bulkbar expanded: 4 action panels with
                                       per-action forms; csrf + action hidden inputs
app/views/subnets/_bulk_response.php   wrapper: flash banner + table fragment
public/css/app.css                     .bulk-panel layout; padding-bottom on main
                                       so content isn't hidden under sticky bulkbar
public/js/app.js                       panel show/hide, typed-delete phrase rewrite,
                                       ids[] injection on htmx:configRequest,
                                       selection-clear on successful bulk swap
```

## Action endpoint

`POST /subnets/_bulk`

| Form field | Notes |
| --- | --- |
| `csrf` | required (session token) |
| `action` | `status` / `description` / `assignment` / `delete` |
| `ids[]` | required, ≥ 1 valid integer subnet id |
| `new_status` | required when `action=status` (`available`/`assigned`/`reserved`) |
| `mode` | required when `action=description` or `assignment` (`replace`/`prefix`/`suffix`) |
| `text` | required when `action=description` or `assignment` |
| `confirm_text` | required when `action=delete`; must equal `DELETE N subnet[s]` |

Response: HTML fragment — flash banner + the rendered subnet-list table
based on the current filter state. Swapped into `#results` by HTMX.

## Server-side guarantees

1. **CSRF + auth checked first.** Missing CSRF → 400.
2. **Selection materialized in one `IN (?)` query.** If the row count
   doesn't match the id count, the whole batch is rejected with `"Some
   selected subnets no longer exist."` — no partial mutation.
3. **All mutations run inside a single `Db::transaction`.** A failure mid-batch
   rolls back the entire change set.
4. **Per-row audit log + batch summary.** Each affected row gets a
   `bulk.subnet.<action>.row` entry with before/after JSON; the batch
   itself gets a `bulk.subnet.<action>` row keyed by a generated batch
   UUID in `entity_ref`. Easy to recover an individual row's prior state;
   easy to audit "what did batch X do?"
5. **Status/description/assignment skips no-ops.** If the new value equals
   the current value, no UPDATE and no audit row.
6. **Delete cascade is per-row.** Each subnet's `ip_overrides` in
   `[start_addr, end_addr]` are deleted first. The batch summary records
   the total cascaded count.

## Client-side flow

```
selected = Set of subnet ids       (lives in app.js, survives HTMX swaps)
   ↑ filled by row click, ck-all, drag-select

[Set status…] [Edit description…] [Edit assignment…] [Delete…]
   ↓ data-bulk-action="X" → show #bulk-X-form panel
   ↓ panel inputs filled by user; Submit fires hx-post

htmx:configRequest (bulk-panel form) → inject ids[] from Set
htmx:afterSwap (bulkInFlight) → clear Set, hide panels, re-wire rows
```

The bulkbar lives in `subnets/index.php` (the full-page wrapper), NOT in
the `_table` fragment, so it isn't replaced when filters/sort/pagination
swap `#results`. Only the table area changes.

## Typed-delete confirmation

When the user clicks **Delete…**, the bulkbar panel asks them to type the
exact phrase shown in the form:

> Type `DELETE 5 subnets` to confirm

That phrase is rewritten by JS based on the live selection size (`subnet`
singular if N=1). The server independently validates `$confirm` ===
`"DELETE $count $noun"` before doing anything. Wrong phrase → error
banner, no mutation.

## Decisions

- **Always-cascade on bulk delete**, like single-subnet delete. The
  cascaded count surfaces in the per-row audit summary and the batch row.
  A "keep overrides" option was deferred — nobody's asked for it.
- **Bulk endpoints return rendered HTML, not JSON.** HTMX swaps it
  straight in; no client-side rendering needed. Means the bulk endpoint
  reads the current filter params again to rebuild the right table view.
- **No-op rows are skipped, not failed.** "Set status=assigned" on a row
  that's already assigned writes no UPDATE and no audit row. The batch
  summary count reflects all *targeted* rows; per-row audit count
  reflects rows actually mutated. Reviewing the audit log makes the
  difference visible.
- **`bulk.subnet.<action>` and `bulk.subnet.<action>.row`** are distinct
  audit actions. `entity_type='bulk'` for the summary, `entity_type='subnet'`
  for per-row, so the audit-log viewer (Stage 7) can filter either way.
- **Description/assignment edits are capped** to their column max via
  `mb_substr` after applying prefix/suffix. No 422 on accidentally too-long
  suffix — gets silently truncated, with the audit before/after telling
  the story.

## Verification

Seed: 5 /24s + 2 overrides inside the first.

| Test | Result |
| --- | --- |
| Bulk status → assigned on ids 1,2,3 | flash "Set status=assigned on 3 subnets"; DB confirms; #4 #5 unchanged |
| Bulk description prefix `[X] ` on 1,2 | "[X] alpha", "[X] beta"; #3 #4 #5 unchanged |
| Bulk assignment replace `reassigned` on 1,3 | rows 1 & 3 reassigned; row 5 "do not touch" preserved |
| Bulk delete wrong phrase (`delete em`) on 2,4 | error banner, 0 deletions |
| Bulk delete correct phrase (`DELETE 2 subnets`) on 2,4 | flash "Deleted 2 subnets"; rows gone |
| Bulk delete on #1 (has 2 overrides) | flash "Deleted 1 subnet and 2 cascaded IP record(s)"; both ip_overrides rows gone |
| Stale id (3 + 9999) | error "Some selected subnets no longer exist"; #3 status unchanged (no partial mutation) |
| Empty selection | error "No subnets selected" |
| Missing CSRF | **400** |
| `audit_log` | 6 `bulk.*.row` rows + 5 batch summaries with distinct batch UUIDs |
| `error.log` | empty |

Audit-log shape sample (delete-with-cascade run):
```
#15 bulk.subnet.delete.row    subnet   10.0.0.0/24       Bulk delete (cascaded 2 IP records)
#16 bulk.subnet.delete        bulk     caa3ae3c…         Bulk delete: 1 subnet, 2 IP record(s) cascaded
```

## What's intentionally deferred

- Bulk **split** / bulk **join** UX (you'd have to enforce homogeneous
  selection on the client). Not requested; defer.
- Bulk **clear PTR** action — this is the Stage 9 PowerDNS work.
- Inline edit on selected rows ("edit description in place across all
  selected without the panel form") — the panel UX is fine for now.
