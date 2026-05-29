-- Stage 9: PTR cleanup queue for freed IPv4 subnets.
--
-- When a subnet transitions back to status 'available' (it is freed/cancelled), any
-- reverse-DNS PTR records still present for its addresses on PowerDNS become stale.
-- Rather than diffing modified_at on every run, we enqueue the work at the moment of
-- freeing: SubnetController sets ptr_clear_needed = 1 on the available-transition, and
-- bin/dns-ptr-cleanup.php drains the queue, deletes the in-range PTRs, then clears the
-- flag and stamps ptr_cleared_at.
--
-- The flag is event-driven on purpose: import/create insert every row as 'available'
-- (see bin/import-subnets.php), so a "all available subnets" sweep would try to wipe
-- PTRs for the whole imported tree. Only a genuine transition enqueues. Existing rows
-- default to 0 (no backfill).

ALTER TABLE subnets ADD COLUMN ptr_clear_needed INTEGER NOT NULL DEFAULT 0
    CHECK (ptr_clear_needed IN (0, 1));

ALTER TABLE subnets ADD COLUMN ptr_cleared_at TEXT;   -- UTC ts of last successful clear

-- Partial index keeps the hourly drain query (status='available' AND ptr_clear_needed=1)
-- cheap — it only indexes the small set of rows actually awaiting cleanup.
CREATE INDEX IF NOT EXISTS idx_subnets_ptr_clear_needed
    ON subnets(ptr_clear_needed) WHERE ptr_clear_needed = 1;
