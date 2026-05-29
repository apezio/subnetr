-- Stage 1: admins, audit_log, login_attempts.

CREATE TABLE IF NOT EXISTS admins (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    username        TEXT NOT NULL UNIQUE,
    password_hash   TEXT NOT NULL,
    display_name    TEXT NOT NULL,
    is_active       INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    created_at      TEXT NOT NULL,
    last_login_at   TEXT
);

CREATE TABLE IF NOT EXISTS audit_log (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    ts              TEXT    NOT NULL,            -- 'YYYY-MM-DD HH:MM:SS.uuuuuu' UTC
    admin_id        INTEGER,                     -- NULL for CLI / system actions
    action          TEXT    NOT NULL,            -- e.g. 'subnet.create', 'auth.login.success'
    entity_type     TEXT    NOT NULL,            -- 'subnet','ip','admin','auth','bulk','import'
    entity_ref      TEXT    NOT NULL,            -- '10.0.0.0/24', a username, a batch uuid, etc.
    summary         TEXT    NOT NULL,
    before_json     TEXT,
    after_json      TEXT
);
CREATE INDEX IF NOT EXISTS idx_audit_ts          ON audit_log(ts);
CREATE INDEX IF NOT EXISTS idx_audit_admin_ts    ON audit_log(admin_id, ts);
CREATE INDEX IF NOT EXISTS idx_audit_entity      ON audit_log(entity_type, entity_ref);

CREATE TABLE IF NOT EXISTS login_attempts (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    ts              TEXT    NOT NULL,            -- 'YYYY-MM-DD HH:MM:SS' UTC
    ip              BLOB    NOT NULL,            -- packed inet_pton bytes (4 or 16)
    username        TEXT    NOT NULL,
    success         INTEGER NOT NULL CHECK (success IN (0, 1))
);
CREATE INDEX IF NOT EXISTS idx_attempts_ip_ts    ON login_attempts(ip, ts);
CREATE INDEX IF NOT EXISTS idx_attempts_user_ts  ON login_attempts(username, ts);
