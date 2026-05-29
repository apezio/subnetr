-- Stage 12: per-admin API tokens.
-- Tokens are read-only by default; can_write=1 permits writing the subnet
-- description field (the only writable field exposed by the API).
-- Only the SHA-256 hash of the token is stored — never the plaintext.

CREATE TABLE IF NOT EXISTS api_tokens (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id      INTEGER NOT NULL REFERENCES admins(id),
    token_hash    TEXT    NOT NULL UNIQUE,            -- hash('sha256', plaintext)
    label         TEXT    NOT NULL DEFAULT '',        -- e.g. 'whmcs'
    can_write     INTEGER NOT NULL DEFAULT 0 CHECK (can_write IN (0, 1)),
    is_active     INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at    TEXT    NOT NULL,                   -- 'YYYY-MM-DD HH:MM:SS.uuuuuu' UTC
    last_used_at  TEXT                                -- nullable; updated on each use
);

CREATE INDEX IF NOT EXISTS idx_api_tokens_hash  ON api_tokens(token_hash);
CREATE INDEX IF NOT EXISTS idx_api_tokens_admin ON api_tokens(admin_id);
