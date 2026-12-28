# clbrain/php

Sends an app's events to a CLBrain brain (`clbrain serve`, SPEC §15.7). Plain PHP 8.2+, PDO,
no framework. Laravel apps use [`clbrain/laravel`](../laravel), which sits on top of this.

- **Outbox in the app's own database.** `Outbox::record()` writes a row on the app's connection,
  so it commits or rolls back with the order or sale it describes. It never throws: if the row
  can't be written, it logs and the app carries on.
- **A sender posts the rows** (cron every minute, and/or after each response). Signed with the
  source's secret (HMAC-SHA256 over `"<timestamp>.<body>"`), retried with backoff (30 s, 1 min,
  2 min … 1 h). A down brain costs one try per run. A body the brain refuses as bad (400, 413) is
  marked `failed` and shown by `stuck`, never retried by itself.
- **No doubles.** The brain saves `source + external_id` once and answers "duplicate" after,
  and the outbox has a unique `external_id` too.

## Use

```php
use CLBrain\{Event, Outbox, Sender, Client};

// 1. once: the table (or run schema/mysql.sql as a migration)
(new Outbox($pdo))->createTable();

// 2. inside the app's transaction, after the change
(new Outbox($pdo))->record(Event::make(
    source: 'commy',
    externalId: "order/{$order->id}/created",
    text: "Grace added order CBG-1042 for Mia: 2 ube cakes, due Dec 30.",
    time: new DateTimeImmutable(),
    thread: "commy:order/{$order->id}",
    author: ['name' => 'Grace', 'role' => 'staff', 'id' => 'clauth:user/abc'],
    refs: ["commy:order/{$order->id}"],
));

// 3. cron: bin/clbrain.php
exit(Sender::main($pdo, $argv));   // send | status | stuck | retry <id> | prune
```

Settings (environment, or the array passed as `$env`): `CLBRAIN_URL` (the brain's events URL,
e.g. `http://127.0.0.1:8787/v1/orgs/alab-apparel/events`), `CLBRAIN_SOURCE`, `CLBRAIN_SECRET`
(from `clbrain source add <name> --org <slug>`), `CLBRAIN_ENABLED` (`false` = keep queueing, send
nothing; turning it back on catches up).

Write events in plain words a person would understand, never internal event names or whole
records (SPEC §11.3: "sales order raised directly" read as "not from a quote").

## 0.3.0: heartbeat, paused brains, setup call

- **Heartbeat.** `send` posts `{package, version, outbox: {pending, failed, last_sent}}` to the brain's
  `…/heartbeat` at most every 15 minutes, so the Platform tab shows which version each app runs.
  `CLBRAIN_HEARTBEAT=off` stops it. Old brains answer 404; that is ignored.
- **Paused brain.** A 423 (the app is paused on the Platform tab) holds every event and tries again a
  minute later without counting a failed try, so resuming sends everything at once.
- **Setup call.** `CLBrain\Setup::handle($key, $method, $path, $body, $ts, $sig, $save, $accounts)` checks
  a request signed with the app's `CLBRAIN_SETUP_KEY` and either saves the settings the Platform tab sent
  (`POST /clbrain/setup`: `{brain, url, source, secret, accounts, enabled}`) or lists the app's accounts
  (`GET /clbrain/accounts`). Wire it to the app's own route and keep the settings where the app keeps its config.

## Tests

`php connectors/php/tests/run.php` (unit, SQLite + fake transport) and
`test/php-connector.test.ts` (against a real `clbrain serve`, skipped without php).

## Installing in an app

Until it is on Packagist, copy `src/`, `schema/` and `composer.json` into the app (e.g.
`lib/clbrain-php/`) and autoload `CLBrain\` from `lib/clbrain-php/src/`. Note the version from
`composer.json` beside it. First user: Alab ERP (`backend/lib/clbrain-php`, `Domain\BrainFeed`).

## Reading

`CLBrain\Reader` asks the brain what it knows, with the same secret:

```php
$r = CLBrain\Reader::fromEnv();          // CLBRAIN_URL (with or without /events), SOURCE, SECRET
$r->about('alab-erp:order/12');          // events about the record + the pages they were filed into
$r->page('DonJJang'); $r->digest('2026-12-27'); $r->recall('unpaid invoices');
$r->ask('Which invoices are still unpaid?'); // only if clbrain serve runs with --allow-ask
```

Answers are arrays; on any failure `null`, with `lastError()` / `lastStatus()`. It never throws.

Not yet: Clauth tokens (SPEC §15.6), Postgres savepoints, the Brain panel.
