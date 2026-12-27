# Vendored CLBrain connectors

Copied from `CLBrain/_projects/clbrain/app/connectors/{php,laravel}` (0.2.0) on 2026-12-27, until the
packages are on Packagist. Installed through Composer path repositories (`composer.json`).

## Local change: 0.2.1 (per-brain outbox rows)

Clauth serves many organizations, and each organization has its own brain (own URL, own source secret).
0.2.0 sends every outbox row to one URL. 0.2.1 adds an optional `brain` column so one table can feed
several brains:

- `clbrain/php` `Outbox::__construct($pdo, $table, ?string $brain = null)`: when `brain` is set, record()
  writes it and flush/stats/stuck/retry/prune only touch that brain's rows. `null` = 0.2.0 behaviour.
- `clbrain/php` `Sender::main` reads `CLBRAIN_BRAIN` (and keys its send lock on URL + brain).
- `schema/*.sql` and the Laravel migration: nullable `brain` column (the migration adds it to an existing table).
- `clbrain/laravel` `Brain`: config `brain` → `brain()`, written on each row, passed to `outbox()`, and
  `env()` gives `CLBRAIN_BRAIN`. Config key `brain` (env `CLBRAIN_BRAIN`, default empty).

Nothing else changed. Upstream should take this change (or an equivalent) before the next Clauth update
of these files.
