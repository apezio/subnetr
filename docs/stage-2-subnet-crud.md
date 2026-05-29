# Stage 2 — Subnet CRUD

**Checkpoint:** "Create, view, edit, delete subnets through the UI, with
real CIDR validation, overlap detection, and optimistic concurrency."

## What shipped

```
migrations/002_stage2_subnets.sql       subnets table + 6 indexes + uniq (family,start,prefix)
app/IpMath.php                          pure v4 helpers (uint32 ints, no objects)
tests/run.php                           assertion-based runner
tests/IpMath_test.php                   40 assertions
app/Controllers/SubnetController.php    index/newForm/create/show/editForm/update/delete
app/views/subnets/
  _form.php                             shared create/edit field block
  new.php                               wraps _form
  edit.php                              wraps _form, passes modified_at_seen
  show.php                              metadata card + computed-network card + actions
  index.php                             simple sortable table (Stage 3 swaps in HTMX)
```

## Schema

```sql
CREATE TABLE subnets (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    family          TEXT NOT NULL DEFAULT 'v4' CHECK (family IN ('v4','v6')),
    prefix          INTEGER NOT NULL CHECK (prefix BETWEEN 0 AND 128),
    start_addr      INTEGER NOT NULL,  -- uint32 in v4 (fits in INTEGER's 64-bit signed)
    end_addr        INTEGER NOT NULL,
    start_v6        BLOB,              -- reserved
    end_v6          BLOB,              -- reserved
    description     TEXT NOT NULL DEFAULT '',
    status          TEXT NOT NULL DEFAULT 'available'
                         CHECK (status IN ('available','assigned','reserved')),
    assignment      TEXT NOT NULL DEFAULT '',
    notes           TEXT,
    created_at      TEXT NOT NULL,
    modified_at     TEXT NOT NULL,
    modified_by     INTEGER NOT NULL REFERENCES admins(id)
);
```
Indexes: `start_addr`, `end_addr`, `prefix`, `status`, `modified_at`,
`description`. Unique `(family, start_addr, prefix)` prevents exact duplicates.

## IpMath surface

```
ipToInt(string) ?int           formatCidr(int $start, int $prefix) string
intToIp(int) string            containsIp(int $start, int $end, int $ip) bool
netmask(int $prefix) int       overlaps(int $s1, int $e1, int $s2, int $e2) bool
wildcard(int $prefix) int      sibling(int $start, int $prefix) ?array
blockSize(int $prefix) int     usableCount(int $prefix) int
parseCidr(string) ?array
endAddr(int $start, int $prefix) int
```
- All v4 addresses are `uint32` PHP ints; no allocation in the hot path.
- `parseCidr` rejects unaligned input (`10.0.0.5/24`), bad prefixes,
  malformed strings.
- `sibling()` is the building block Stage 5 (join) will lean on.

## Decisions

- **Hand-rolled, not a library.** Rationale documented in
  [README.md](README.md). Hot paths take uint32; a library would round-trip
  through objects.
- **Optimistic concurrency** via a hidden `modified_at_seen` field on the
  edit form. Mismatched timestamp → 422 with a clear "modified by someone
  else" message rather than a silent clobber. Cheap, deterministic.
- **Overlap detection runs as a single indexed range query** on
  `start_addr/end_addr`, excludes the row itself on update.
- **CIDR is editable.** Renaming a block to a new aligned range is a real
  operation; alignment + overlap-with-others are re-checked.
- **Delete is hard delete.** No soft-delete; the audit log captures
  `before_json` so accidental destruction is recoverable from the log via
  manual reconstruction. (Stage 6 will bring typed-name bulk-delete UX.)

## Verification

```
$ php tests/run.php
--- Test run ---
passed: 40
failed: 0
```

End-to-end against real SQLite + dev server:

| Step | Result |
| --- | --- |
| Login | 302 |
| Create `10.0.0.0/24` | 302 → `/subnets/1` |
| Create overlapping `10.0.0.0/25` | **409** with `Overlaps existing subnet 10.0.0.0/24 (id #1)` |
| Create unaligned `10.0.0.5/24` | **422** with alignment error |
| Show `/subnets/1` | 200, computed Network/Broadcast/Netmask/Wildcard/Usable range rendered |
| Edit with current `modified_at_seen` | 302; DB reflects new description+status |
| Edit with stale `modified_at_seen` | **422** with conflict message, no clobber |
| Delete | 302 → `/subnets`; subsequent GET → 404 |
| `audit_log` | `subnet.create` → `subnet.update` → `subnet.delete` |
| `error.log` | empty |

## What's intentionally deferred

- Per-IP list and per-IP edit → Stage 4.
- Split / Join → Stage 5.
- Bulk actions on the show page → Stage 6.
