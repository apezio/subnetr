# Stage 5 — Split & Join

**Checkpoint:** "Split a /24 into 4 /26s and join two of them back. Per-IP
overrides survive both operations because they're not tied to subnet rows
— their enclosing subnet is computed by longest-prefix match at query
time."

## What shipped

```
app/Controllers/SubnetController.php
   + splitForm()              GET /subnets/{id}/split — picker + live preview
   + splitPreviewFragment()   GET /subnets/{id}/split/_preview — HTMX fragment
   + split()                  POST /subnets/{id}/split — transactional commit
   + joinForm()               GET /subnets/{id}/join — sibling lookup + preview
   + join()                   POST /subnets/{id}/join — transactional commit
   + nestedBlocker()          rejects splits when something sits inside
   + joinInfo()               sibling math + DB lookup + can_join reason
   + splitPreview()           first-few + truncation flag
app/views/subnets/split.php           target-prefix picker with HTMX live preview
app/views/subnets/_split_preview.php  swappable preview fragment
app/views/subnets/join.php            side-by-side A / B / Resulting parent cards
app/views/subnets/show.php            + Split… and Join… buttons in row-actions
app/routes.php                        + 5 routes (split form, preview fragment,
                                        split commit, join form, join commit)
```

## Split algorithm

1. `target_prefix > parent.prefix && target_prefix ≤ 32`
2. Refuse if `SELECT 1 FROM subnets WHERE start_addr >= parent.start AND
   end_addr <= parent.end AND id != parent.id` returns a row.
3. In one transaction: insert `2^(target - parent)` children with
   `prefix=target`, `start = parent.start + i*size`,
   `description = parent.description`, `notes = parent.notes`,
   `status='available'`, `assignment=''`. Then `DELETE` the parent.
4. Audit `subnet.split` with `before = parent`, `after = {children:[...]}`.
5. Redirect to `/subnets?q=<parent_cidr>` so the user lands looking at
   the new children.

## Join algorithm

1. Compute sibling deterministically from `(start, prefix)` using
   `IpMath::sibling()`.
2. `SELECT * FROM subnets WHERE family=? AND start_addr=? AND prefix=?` to
   find the sibling row; if missing → reason explains and Confirm is hidden.
3. Inside a transaction: `INSERT` parent at `parent_prefix = prefix - 1`
   with merged metadata (description = A's if equal else
   `"merged: A / B"` truncated to 100 chars; notes concatenated with
   `\n---\n`; status `available`; assignment cleared), then `DELETE`
   both children.
4. Audit `subnet.join` with `before = {a, b}`, `after = {parent}`.
5. Redirect to `/subnets/<new_parent_id>`.

## Why `ip_overrides` survives both

`ip_overrides.ip` has **no FK to `subnets.id`**. Each query picks the
enclosing subnet via:

```sql
SELECT ... FROM subnets
WHERE family='v4' AND start_addr <= :ip AND end_addr >= :ip
ORDER BY prefix DESC LIMIT 1
```

After a split, the override row's enclosing subnet is now one of the new
children. After a join, it's the new parent. The override row itself is
never touched. **Verified in the smoke test:** an override at `10.0.0.42`
attached to the `/24`, then attached to the `/25` post-split, then
attached to the rebuilt `/24` post-join — same row, no rewrites.

## Decisions

- **Children inherit description + notes, but not assignment or status.**
  The user split a named block (e.g. "DMZ subnet") — keeping description
  preserves the human-readable label. Assignment / status are per-bucket
  decisions, so they reset.
- **Join metadata is auto-picked, not asked.** Description merges
  intelligently; status goes to `available`; user can `Edit` the parent
  immediately afterwards. Reduces clicks for the common case where the
  user just wants to re-merge an earlier split.
- **No support for re-merging more than two siblings in one click.** A
  /24 → join-from-4-/26s = chain of joins. The plan only specifies pair
  joins; multi-join would be a Stage 6/7 bulk shape.
- **Refuse split at the parent-with-nested-subnet level**, not at the
  per-child level. The plan called this out explicitly: "any nested subnet
  blocks the split — the user must remove or join them first."
- **No optimistic concurrency on split/join.** Parent metadata isn't being
  edited — it's being destroyed. The next operator's view will refresh on
  redirect either way.

## Verification

Seed:
- `10.0.0.0/24` ("split test block") — to split + later re-join
- `172.16.0.0/24` + nested `172.16.0.64/26` — to verify split refusal
- Two per-IP overrides: `10.0.0.42` and `10.0.0.200`, both with
  `assignment` set, that straddle the eventual /25 boundary

| Step | Outcome |
| --- | --- |
| GET `/subnets/1/split` | 200, default `target_prefix=25`, preview shows 2 children with correct CIDRs |
| GET `/subnets/1/split/_preview?target_prefix=26` | fragment with 4 children, correct CIDRs, no `<head>` |
| POST `/subnets/1/split` `target_prefix=25` | 302 → `/subnets?q=10.0.0.0%2F24`. Parent gone; children `#4 10.0.0.0/25` and `#5 10.0.0.128/25` exist |
| Override `10.0.0.42` now enclosed by | `#4 10.0.0.0/25` — assignment intact |
| Override `10.0.0.200` now enclosed by | `#5 10.0.0.128/25` — assignment intact |
| POST `/subnets/2/split` (the /24 with nested /26) | **409** with `Cannot split: nested subnet 172.16.0.64/26 (id #3) sits inside this block` |
| GET `/subnets/4/join` | 200, side-by-side A=10.0.0.0/25 and B=10.0.0.128/25, "Resulting parent: 10.0.0.0/24" |
| POST `/subnets/4/join` | 302 → `/subnets/6`. Both children gone; new parent `#6 10.0.0.0/24` exists |
| Both overrides now enclosed by | `#6 10.0.0.0/24` — assignments still intact |
| GET `/subnets/6/join` (sibling 10.0.1.0/24 not managed) | error flash `Sibling 10.0.1.0/24 is not a managed subnet — create it first, or split a covering /23.` Confirm button absent |
| Audit chain | `subnet.split  10.0.0.0/24  Split 10.0.0.0/24 into 2 × /25` → `subnet.join  10.0.0.0/24  Joined 10.0.0.0/25 + 10.0.0.128/25 → 10.0.0.0/24` |
| `var/log/error.log` | empty |

## What's intentionally deferred

- Bulk split / bulk join → Stage 6 if useful.
- Multi-child join (4 siblings → grandparent in one click) → Stage 6 if useful.
- Diff view of metadata that's about to be lost → Stage 7 polish.
