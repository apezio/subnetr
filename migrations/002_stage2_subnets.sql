-- Stage 2: subnets table.
-- v4 uses start_addr/end_addr (uint32 stored in SQLite INTEGER, which is 64-bit signed).
-- v6 columns are reserved as BLOB(16) placeholders for a later stage.

CREATE TABLE IF NOT EXISTS subnets (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    family          TEXT    NOT NULL DEFAULT 'v4' CHECK (family IN ('v4', 'v6')),
    prefix          INTEGER NOT NULL CHECK (prefix BETWEEN 0 AND 128),
    start_addr      INTEGER NOT NULL,
    end_addr        INTEGER NOT NULL,
    start_v6        BLOB,
    end_v6          BLOB,
    description     TEXT    NOT NULL DEFAULT '',
    status          TEXT    NOT NULL DEFAULT 'available'
                            CHECK (status IN ('available', 'assigned', 'reserved')),
    assignment      TEXT    NOT NULL DEFAULT '',
    notes           TEXT,
    created_at      TEXT    NOT NULL,
    modified_at     TEXT    NOT NULL,
    modified_by     INTEGER NOT NULL REFERENCES admins(id)
);

CREATE INDEX IF NOT EXISTS idx_subnets_start_addr  ON subnets(start_addr);
CREATE INDEX IF NOT EXISTS idx_subnets_end_addr    ON subnets(end_addr);
CREATE INDEX IF NOT EXISTS idx_subnets_prefix      ON subnets(prefix);
CREATE INDEX IF NOT EXISTS idx_subnets_status      ON subnets(status);
CREATE INDEX IF NOT EXISTS idx_subnets_modified_at ON subnets(modified_at);
CREATE INDEX IF NOT EXISTS idx_subnets_description ON subnets(description);
CREATE UNIQUE INDEX IF NOT EXISTS uniq_subnets_block
    ON subnets(family, start_addr, prefix);
