<?php

/*
 * CLBrain connector (clbrain/laravel, vendored in packages/clbrain). Clauth serves many organizations and each
 * organization has its own brain, so Clauth does not use the package's single-brain default: App\Services\BrainFeed
 * builds one Brain per mapped organization and the outbox's `brain` column keeps their rows apart.
 *
 *   CLBRAIN_URL=http://127.0.0.1:8787/v1/orgs/{brain}/events   (empty = off: nothing is written or sent)
 *   CLBRAIN_ORGS=<clauth org slug or id>=<brain slug>,...       (unmapped organizations write nothing)
 *   CLBRAIN_SETUP_KEY=...                                      (0.3.0: lets the CLBrain Platform tab send these settings itself)
 *   CLBRAIN_SECRET_<BRAIN_SLUG>=...                            (per brain, from `clbrain source add clauth --org <slug>`)
 *   CLBRAIN_ENABLED=true                                       (false = keep queueing, send nothing)
 *
 * Events are only business facts (people joining or leaving, roles, organizations, apps connected), never
 * passwords, tokens, codes, sign-in attempts or IP addresses. See docs/SUPPORT-PLAYBOOK.md "CLBrain connector".
 */

$orgs = [];
foreach (array_filter(array_map('trim', explode(',', (string) env('CLBRAIN_ORGS', '')))) as $pair) {
    [$id, $slug] = array_map('trim', explode('=', $pair, 2)) + [1 => ''];
    if ($id !== '' && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/', $slug)) {
        $orgs[$id] = $slug;
    }
}
$secrets = [];
foreach (array_unique(array_values($orgs)) as $slug) {
    $secrets[$slug] = (string) env('CLBRAIN_SECRET_'.strtoupper(str_replace('-', '_', $slug)), '');
}

return [
    // The package's own default Brain stays off (no single brain for all of Clauth). See `url_template`.
    'url' => '',
    'secret' => '',
    'brain' => '',

    // The brain server's events URL, with {brain} for the organization's brain slug. A plain server address
    // (http://127.0.0.1:8787) gets /v1/orgs/{brain}/events added. Empty = the connector is off.
    'url_template' => env('CLBRAIN_URL', ''),

    // Clauth organization slug (or id) => brain slug. Only these organizations feed a brain. A setup call
    // from the CLBrain Platform tab adds its organizations here too (laid over by the package, see BrainFeed).
    'orgs' => $orgs,

    // Brain slug => this source's signing secret in that brain. Never commit them.
    'secrets' => $secrets,

    'source' => env('CLBRAIN_SOURCE', 'clauth'),

    'enabled' => env('CLBRAIN_ENABLED', true),

    'connection' => env('CLBRAIN_DB_CONNECTION'),

    // The only event types Clauth sends (BrainFeed::record() skips anything else).
    'events' => [
        'person.joined', 'person.left', 'person.org_role_changed',
        'access.granted', 'access.changed', 'access.removed',
        'org.created', 'org.archived', 'org.restored',
        'app.connected', 'app.disconnected',
    ],

    'links' => [],

    // 0.3.0 setup call (POST /clbrain/setup, GET /clbrain/accounts): only with a key of 32+ characters, from
    // `clbrain platform link clauth --url <Clauth URL>` on the brain server. Empty = no setup routes.
    'setup_key' => env('CLBRAIN_SETUP_KEY', ''),

    // Several-brains shape a setup call fills (brain slug => secret/source); Clauth's own settings stay above.
    'brains' => [],

    // Heartbeat every 15 minutes from `clbrain:orgs send`: package version + outbox counts (0.3.0).
    'heartbeat' => env('CLBRAIN_HEARTBEAT', true),

    // Clauth schedules its own per-brain commands (routes/console.php: clbrain:orgs), not the package's.
    'schedule' => false,
    'send_after_commit' => false,
    'queue' => null,
    'read_timeout' => 10,
    'stuck_hours' => 24,
    'keep_days' => 30,
];
