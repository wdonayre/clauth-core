-- clbrain/php outbox (MySQL 8 / MariaDB). Events wait here until the brain answers.
-- Times are UTC. Delivered rows are kept 30 days (Outbox::prune) for count checks.
CREATE TABLE IF NOT EXISTS clbrain_outbox (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    brain       VARCHAR(63) NULL,
    external_id VARCHAR(200) NOT NULL,
    body        MEDIUMTEXT NOT NULL,
    status      VARCHAR(10) NOT NULL DEFAULT 'pending',
    attempts    INT UNSIGNED NOT NULL DEFAULT 0,
    next_at     DATETIME NOT NULL,
    last_error  VARCHAR(500) NULL,
    created_at  DATETIME NOT NULL,
    sent_at     DATETIME NULL,
    UNIQUE KEY uq_clbrain_outbox_ext (external_id),
    KEY idx_clbrain_outbox_due (status, next_at),
    KEY idx_clbrain_outbox_brain (brain, status, next_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
