-- Stage 4: sparse per-IP customizations.
-- Only rows for IPs whose data differs from the default (status=available,
-- no assignment, no notes). A /18 with no overrides has 0 rows here.
-- No FK to subnets.id — IPs are tied to the *current* enclosing subnet
-- computed at query time, so split/join don't have to rewrite this table.

CREATE TABLE IF NOT EXISTS ip_overrides (
    ip              INTEGER NOT NULL PRIMARY KEY,           -- uint32 (v4 only in v1)
    status          TEXT    NOT NULL DEFAULT 'available'
                            CHECK (status IN ('available','assigned','reserved')),
    assignment      TEXT    NOT NULL DEFAULT '',
    notes           TEXT,
    ptr_cache       TEXT,                                    -- populated in v2 (PowerDNS)
    ptr_cached_at   TEXT,                                    -- populated in v2
    created_at      TEXT    NOT NULL,
    modified_at     TEXT    NOT NULL,
    modified_by     INTEGER NOT NULL REFERENCES admins(id)
);

CREATE INDEX IF NOT EXISTS idx_ip_overrides_status      ON ip_overrides(status);
CREATE INDEX IF NOT EXISTS idx_ip_overrides_modified_at ON ip_overrides(modified_at);
