-- clbrain/php outbox (SQLite). Same columns as mysql.sql.
CREATE TABLE IF NOT EXISTS clbrain_outbox (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    brain       TEXT NULL,
    external_id TEXT NOT NULL UNIQUE,
    body        TEXT NOT NULL,
    status      TEXT NOT NULL DEFAULT 'pending',
    attempts    INTEGER NOT NULL DEFAULT 0,
    next_at     TEXT NOT NULL,
    last_error  TEXT NULL,
    created_at  TEXT NOT NULL,
    sent_at     TEXT NULL
);
CREATE INDEX IF NOT EXISTS idx_clbrain_outbox_due ON clbrain_outbox (status, next_at);
CREATE INDEX IF NOT EXISTS idx_clbrain_outbox_brain ON clbrain_outbox (brain, status, next_at);
