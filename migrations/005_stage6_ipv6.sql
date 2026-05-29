-- Stage 6: activate IPv6 support.
--
-- v6 subnets store their bounds in the reserved start_v6/end_v6 BLOB(16) columns
-- (16-byte, big-endian inet_pton bytes) and keep start_addr/end_addr at the 0
-- sentinel to satisfy the NOT NULL constraint. SQLite compares BLOBs with memcmp,
-- and inet_pton emits big-endian bytes, so start_v6 <= :ip AND end_v6 >= :ip is a
-- correct numeric range test and ORDER BY start_v6 sorts addresses in order.

-- The original uniqueness index keyed on start_addr collides for v6 rows (they all
-- share start_addr = 0). Replace it with one partial unique index per family.
DROP INDEX IF EXISTS uniq_subnets_block;

CREATE UNIQUE INDEX IF NOT EXISTS uniq_subnets_block_v4
    ON subnets(start_addr, prefix) WHERE family = 'v4';

CREATE UNIQUE INDEX IF NOT EXISTS uniq_subnets_block_v6
    ON subnets(start_v6, prefix) WHERE family = 'v6';

CREATE INDEX IF NOT EXISTS idx_subnets_start_v6 ON subnets(start_v6);
CREATE INDEX IF NOT EXISTS idx_subnets_end_v6   ON subnets(end_v6);

-- Sparse per-IPv6-address customizations. A v6 /64 can't be enumerated, so unlike
-- ip_overrides there is no listing UI — rows are created on demand when an operator
-- edits a specific address. Keyed by the 16-byte binary address.
CREATE TABLE IF NOT EXISTS ip_overrides_v6 (
    ip              BLOB    NOT NULL PRIMARY KEY,           -- 16-byte inet_pton bytes
    status          TEXT    NOT NULL DEFAULT 'available'
                            CHECK (status IN ('available','assigned','reserved')),
    assignment      TEXT    NOT NULL DEFAULT '',
    notes           TEXT,
    ptr_cache       TEXT,                                    -- reserved (PowerDNS)
    ptr_cached_at   TEXT,                                    -- reserved
    created_at      TEXT    NOT NULL,
    modified_at     TEXT    NOT NULL,
    modified_by     INTEGER NOT NULL REFERENCES admins(id)
);

CREATE INDEX IF NOT EXISTS idx_ip_overrides_v6_status      ON ip_overrides_v6(status);
CREATE INDEX IF NOT EXISTS idx_ip_overrides_v6_modified_at ON ip_overrides_v6(modified_at);
