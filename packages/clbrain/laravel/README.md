# clbrain/laravel

Sends a Laravel app's events to its organization's CLBrain brain (`clbrain serve`, SPEC §15.7).
Built on [`clbrain/php`](../php) (outbox, signing, retries); this package adds the Laravel
parts: a migration, a `Brain` facade, an `artisan clbrain` command, scheduler entries and an
optional queued send. Laravel 11, 12 or 13; PHP 8.2+.

- **Same transaction.** `Brain::record()` writes a `clbrain_outbox` row on the app's own
  connection, so it commits or rolls back with the order or sale it describes. It never
  throws: a bad event or a missing table logs a warning and the app carries on (inside a
  transaction the insert runs in a savepoint, so Postgres doesn't abort the app's work).
- **Never blocks on the brain.** Sending is the scheduler's job (`clbrain send` every minute),
  or a queued job right after commit when `CLBRAIN_SEND_AFTER_COMMIT=true` and a real queue
  worker runs. A down brain costs one try; rows wait and go out oldest first.
- **No doubles.** The brain saves `source + external_id` once; the outbox is unique on
  `external_id` too.

## Install

Until it is on Packagist, copy `connectors/php` and `connectors/laravel` into the app (e.g.
`packages/clbrain/php`, `packages/clbrain/laravel`) and add path repositories:

```json
"repositories": [
  { "type": "path", "url": "packages/clbrain/php" },
  { "type": "path", "url": "packages/clbrain/laravel" }
],
"require": { "clbrain/laravel": "^0.2.1" }
```

Then `composer update clbrain/laravel`, `php artisan migrate`, and in `.env`:

```
CLBRAIN_URL=http://127.0.0.1:8787/v1/orgs/<org-slug>/events
CLBRAIN_SOURCE=commy
CLBRAIN_SECRET=...     # from: clbrain source add commy --org <org-slug>
```

The provider and the `Brain` alias are auto-discovered. `php artisan vendor:publish
--tag=clbrain-config` copies `config/clbrain.php` to pick the event types (`events`) and the
record links (`links`). The app's scheduler must run (`* * * * * php artisan schedule:run`).

## Use

```php
use CLBrain\Laravel\Facades\Brain;

DB::transaction(function () use ($order) {
    $order->save();
    Brain::record('order.created', "order/{$order->id}/created",
        "Grace added order {$order->code} for {$order->customer->name}: 2 ube cakes, due Dec 30.",
        thread: Brain::ref('order', $order->id),
        author: Brain::staff(auth()->user()),           // carries clauth:user/<sub> when the user has one
        refs:   [Brain::ref('order', $order->id)]);
});
```

- `record(type, externalId, text, time?, thread?, author?, refs?, attachments?)`: `type` is
  checked against `config('clbrain.events')` (empty = every type) and is not sent; the brain
  gets the §15.2 envelope.
- `ref('order', 12)` → `commy:order/12`; `url('commy:order/12')` → the record's link from
  `config('clbrain.links')`.
- Write events in plain words a person would understand, never internal event names, whole
  rows, totals or balances the brain would have to add up (SPEC §11.3).

### Several brains (0.2.1)

An app that holds several organizations (Xpenses, Clauth, Commy, CebPOS) sends each one's
events to that organization's brain, from one outbox table (`brain` column):

```php
// config/clbrain.php
'url'    => env('CLBRAIN_URL'),   // the brain server, e.g. http://127.0.0.1:8787
'brains' => ['cakes-by-grace' => ['secret' => env('CLBRAIN_SECRET_CAKES_BY_GRACE')]],
'orgs'   => ['7' => 'cakes-by-grace'],   // the app's organization id => brain slug

Brain::forOrg($expense->organization_id)->record('expense.approved', ...);   // or Brain::to('cakes-by-grace')
```

Each brain posts to `<url>/v1/orgs/<slug>/events` (or its own `url`) with its own secret.
An unmapped org or a brain without a secret writes nothing. Alternatively build one Brain per
organization with config `brain` (`CLBRAIN_BRAIN`) set. `php artisan clbrain send|status|stuck`
runs once per brain; `--brain=<slug>` for one. Migration `…000002` adds the column to an outbox
made before 0.2.1.

## Setup call (0.3.0)

With `CLBRAIN_SETUP_KEY` in `.env` (from `clbrain platform link <app> --url <base>` on the brain server),
the CLBrain Platform tab can install the app for an organization without editing `.env`:

- `POST /clbrain/setup` stores the brain's settings in table `clbrain_settings` (run `php artisan migrate`);
  they are laid over `.env` on the next request or `clbrain send` (`.env` wins for a brain it already names).
- `GET /clbrain/accounts` lists the app's own accounts for the picker. Tell it how, once:

```php
// AppServiceProvider::boot()
\CLBrain\Laravel\Brain::accountsUsing(fn () => Organization::all(['id', 'name'])->map(fn ($o) => ['id' => $o->id, 'name' => $o->name])->all());
```

- A one-brain app reads which accounts feed its brain with `Brain::accounts()`; a several-brains app gets
  them in `orgs` automatically.
- `clbrain send` also sends a heartbeat every 15 minutes (`CLBRAIN_HEARTBEAT=false` stops it).

## Commands

```
php artisan clbrain send          # send due events (scheduled every minute)
php artisan clbrain status        # pending, sent, failed, oldest pending, sending on/off
php artisan clbrain stuck [hours] # not delivered after 24 h, exit 1 if any (scheduled daily 07:00)
php artisan clbrain retry <id>    # send a refused row again
php artisan clbrain prune [days]  # delete delivered rows older than 30 days (scheduled weekly)
```

`CLBRAIN_ENABLED=false` keeps queueing and sends nothing; turning it back on catches up.
`CLBRAIN_SCHEDULE=false` leaves the scheduler alone (run the commands from cron yourself).

## Tests

`composer install && vendor/bin/phpunit` in this folder (Orchestra Testbench, SQLite in
memory, fake brain). `test/laravel-connector.test.ts` in the repo runs the end-to-end test
against a real `clbrain serve` (skipped without php or `vendor/`).

## Reading

Ask the brain what it knows (for a "Brain" panel on an order, a customer, a chat):

```php
Brain::about(Brain::ref('order', 12));   // events about this record + the pages they were filed into
Brain::page('Mia');                      // summary, open facts, latest events
Brain::digest('2026-12-27');             // the day's events, counts per app
Brain::recall('ube cakes for Mia');      // search, no model
Brain::ask('What does Mia usually order?'); // AI answer with sources; only if the server allows it
```

Each returns the brain's answer as an array, or `null` (brain down, refused, not found) with
the reason in `Brain::readError()`. They never throw, so a panel never breaks the page.
`clbrain.read_timeout` (10 s) caps each call. Reads never see `private/` or `inbox/`.

Not yet: Clauth tokens (SPEC §15.6); the Brain panel itself.
