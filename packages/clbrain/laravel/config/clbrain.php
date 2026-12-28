<?php

/*
 * clbrain/laravel settings (SPEC §15.7). Values come from the app's .env:
 *
 *   CLBRAIN_URL=http://127.0.0.1:8787/v1/orgs/<org-slug>/events
 *   CLBRAIN_SOURCE=commy
 *   CLBRAIN_SECRET=...            (from `clbrain source add commy --org <org-slug>`)
 *   CLBRAIN_ENABLED=true          (false = keep queueing, send nothing; on again catches up)
 *   CLBRAIN_SETUP_KEY=...         (0.3.0, optional: the Platform tab then sends the lines above itself)
 */
return [
    // Where events go. Empty = the app has no brain: Brain::record() does nothing at all.
    'url' => env('CLBRAIN_URL', ''),

    // Several brains (0.2.1), for an app that serves several organizations. Leave empty for one
    // brain. With brains listed, `url` is the brain server (http://127.0.0.1:8787) and each
    // brain's events go to <url>/v1/orgs/<slug>/events (or its own 'url'), signed with its own
    // secret. A brain without a secret sends and records nothing.
    //   'brains' => ['cakes-by-grace' => ['secret' => env('CLBRAIN_SECRET_CAKES_BY_GRACE'), 'source' => 'xpenses']],
    'brains' => [],

    // The app's own organization ids => brain slug. Brain::forOrg($id) records to that brain;
    // an id not listed records nothing.
    'orgs' => [],

    // This app's source name, as registered in the brain (lowercase, numbers, dashes).
    'source' => env('CLBRAIN_SOURCE', ''),

    // The source's signing secret. Never commit it.
    'secret' => env('CLBRAIN_SECRET', ''),

    // Optional (0.2.1): the brain this app's rows belong to, when one outbox table feeds several
    // brains and the app builds its own Brain per organization with this set (Clauth does).
    // Most apps use `brains` + `orgs` above instead. Empty = one brain per app.
    'brain' => env('CLBRAIN_BRAIN', ''),

    // false = events still go into the outbox, nothing is sent.
    'enabled' => env('CLBRAIN_ENABLED', true),

    // Database connection that holds `clbrain_outbox`. Must be the connection the app's
    // records are written on, or the event won't share their transaction. null = default.
    'connection' => env('CLBRAIN_DB_CONNECTION'),

    // The event types this app sends (SPEC §15.7: "each app picks its events in one list").
    // Brain::record('order.created', ...) is skipped when its type isn't here.
    // Empty = every type is sent.
    'events' => [
        // 'order.created', 'order.changed', 'order.cancelled',
    ],

    // How a ref (`<source>:<type>/<id>`) becomes a link to the record, so the brain's
    // answers can point straight at it. {id} is replaced. Relative paths use APP_URL.
    'links' => [
        // 'order' => '/orders/{id}',
    ],

    // Sending. The scheduler runs `clbrain send` every minute when `schedule` is on.
    // `send_after_commit` also queues a send right after each committed event (needs a real
    // queue worker; with the sync queue it would post during the web request).
    'schedule' => env('CLBRAIN_SCHEDULE', true),
    'send_after_commit' => env('CLBRAIN_SEND_AFTER_COMMIT', false),
    'queue' => env('CLBRAIN_QUEUE'),

    // 0.3.0 setup call: with a key (from `clbrain platform link <app>` on the brain server), the CLBrain
    // Platform tab can send this app its settings (POST /clbrain/setup, kept in `clbrain_settings`) and
    // list its accounts (GET /clbrain/accounts; tell it how with Brain::accountsUsing()). Empty = off.
    'setup_key' => env('CLBRAIN_SETUP_KEY', ''),

    // Heartbeat every 15 minutes from `clbrain send`: package version and outbox counts (0.3.0).
    'heartbeat' => env('CLBRAIN_HEARTBEAT', true),

    // Seconds a read question (Brain::about(), page(), …) may take before it gives up.
    'read_timeout' => 10,

    // `clbrain stuck` (daily): rows not delivered after this many hours.
    'stuck_hours' => 24,

    // `clbrain prune` (weekly): delivered rows kept this many days, so outbox and brain
    // counts can be compared.
    'keep_days' => 30,
];
