<?php
declare(strict_types=1);

namespace CLBrain\Laravel;

use CLBrain\Client;
use CLBrain\Event;
use CLBrain\Outbox;
use CLBrain\Reader;
use CLBrain\Laravel\Jobs\SendOutbox;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;

/**
 * What a Laravel app calls (through the `Brain` facade) to tell its organization's brain what
 * happened. SPEC §15.7.
 *
 *   DB::transaction(function () use ($order) {
 *       $order->save();
 *       Brain::record('order.created', "order/{$order->id}/created",
 *           "Grace added order CBG-1042 for Mia: 2 ube cakes, due Dec 30.",
 *           thread: Brain::ref('order', $order->id),
 *           author: Brain::staff(auth()->user()),
 *           refs: [Brain::ref('order', $order->id)]);
 *   });
 *
 * The event is a row in `clbrain_outbox` on the app's own connection, so it commits or rolls
 * back with the order. record() never throws and never blocks on the brain: sending is the
 * scheduler's (or a queued job's) work.
 *
 * Several brains (0.2.1): an app that serves several organizations lists them in config
 * `brains` (slug => secret, source, url) and maps its own organization ids to them in `orgs`.
 * Then `url` is the brain server (e.g. http://127.0.0.1:8787) and events are recorded through
 * a scoped Brain: `Brain::forOrg($org->id)->record(...)` or `Brain::to('cakes-by-grace')`.
 * An org not in `orgs`, or a brain without a secret, writes nothing.
 */
final class Brain
{
    /** This package's version, sent in heartbeats. */
    public const VERSION = '0.3.0';

    /** @var (callable():list<array{id:string|int,name:string,brain?:?string}>)|null */
    private static $accountsResolver = null;

    /**
     * The app's own accounts for the CLBrain Platform tab's picker (0.3.0 `GET /clbrain/accounts`).
     * Call once in the app's AppServiceProvider::boot(), e.g.
     *   Brain::accountsUsing(fn () => Organization::all()->map(fn ($o) => ['id' => $o->id, 'name' => $o->name])->all());
     */
    public static function accountsUsing(?callable $fn): void
    {
        self::$accountsResolver = $fn;
    }

    /** @return list<array{id:string,name:string,brain:?string}> */
    public static function listAccounts(): array
    {
        $rows = self::$accountsResolver ? (array) (self::$accountsResolver)() : [];
        $map = (array) config('clbrain.orgs', []);
        $one = (array) app(self::class)->accounts();
        $brain = app(self::class)->brain() ?? (config('clbrain.setup_brains')[0] ?? null);

        return array_values(array_map(fn ($a) => [
            'id' => (string) $a['id'],
            'name' => (string) ($a['name'] ?? $a['id']),
            'brain' => $a['brain'] ?? ($map[(string) $a['id']] ?? (in_array((string) $a['id'], $one, true) ? $brain : null)),
        ], $rows));
    }

    /** Accounts the Platform tab chose for this (one-brain) app; the app decides what an account is. */
    public function accounts(): array
    {
        return array_values(array_map('strval', (array) ($this->config['accounts'] ?? [])));
    }

    /** @var (callable(string,array,string):array{0:int,1:string})|null */
    private $transport = null;

    /** @var (callable(string,string,array,string):array{0:int,1:string})|null */
    private $readTransport = null;

    public function __construct(private readonly DatabaseManager $db, private readonly array $config)
    {
    }

    /** The app has a brain to send to (CLBRAIN_URL set). Without it record() does nothing. */
    public function configured(): bool
    {
        return trim((string) ($this->config['url'] ?? '')) !== '';
    }

    /** Sending is on (CLBRAIN_ENABLED). Off = events still queue. */
    public function enabled(): bool
    {
        return filter_var($this->config['enabled'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * The Brain for one brain of a several-brains app (config `brains`). Its URL is the brain's
     * own `url`, or `<url>/v1/orgs/<slug>/events`. Unknown slug or no secret = a Brain that is
     * not configured, so record() on it does nothing.
     */
    public function to(string $slug): self
    {
        $b = $this->config['brains'][$slug] ?? null;
        $base = rtrim(trim((string) ($this->config['url'] ?? '')), '/');
        $secret = (string) ($b['secret'] ?? '');
        $url = (string) ($b['url'] ?? '') ?: ($base === '' ? '' : "{$base}/v1/orgs/{$slug}/events");
        $config = ['brains' => [], 'orgs' => [], 'brain' => $slug,
            'url' => ($b && $secret !== '') ? $url : '', 'secret' => $secret,
            'source' => (string) ($b['source'] ?? '') ?: $this->source()] + $this->config;
        $scoped = new self($this->db, $config);
        $scoped->transport = $this->transport;
        $scoped->readTransport = $this->readTransport;

        return $scoped;
    }

    /** The Brain for one of the app's organizations (config `orgs`: org id => brain slug); unmapped = not configured. */
    public function forOrg(int|string|null $orgId): self
    {
        $slug = $orgId === null ? null : ($this->config['orgs'][(string) $orgId] ?? $this->config['orgs'][$orgId] ?? null);

        return $this->to($slug ? (string) $slug : '');
    }

    /** The brain this Brain is scoped to (to()/forOrg()); null for the app-wide one. */
    public function brain(): ?string
    {
        $b = trim((string) ($this->config['brain'] ?? ''));

        return $b === '' ? null : $b;
    }

    /** Several-brains mode: config `brains` lists brains. */
    public function multi(): bool
    {
        return !empty($this->config['brains']);
    }

    /** The slugs in config `brains` that can send (secret set and a URL). */
    public function brains(): array
    {
        return array_values(array_filter(array_keys($this->config['brains'] ?? []), fn ($s) => $this->to((string) $s)->configured()));
    }

    public function source(): string
    {
        return (string) ($this->config['source'] ?? '');
    }

    /** Whether this app sends events of this type (config `clbrain.events`; empty = all). */
    public function wants(string $type): bool
    {
        $list = $this->config['events'] ?? [];

        return !$list || in_array($type, $list, true);
    }

    /**
     * Queues one event. Returns true when it is in the outbox (or already was), false when it
     * was skipped (no brain, type not chosen) or could not be written (logged). The app's own
     * work goes on either way.
     *
     * Write `text` in plain words a person would understand, never internal names or whole rows.
     *
     * @param array{name?:string,role?:string,id?:string}|null $author
     * @param list<string> $refs
     * @param list<string> $attachments URLs or storage keys, never file bytes
     */
    public function record(
        string $type,
        string $externalId,
        string $text,
        \DateTimeInterface|string|null $time = null,
        ?string $thread = null,
        ?array $author = null,
        array $refs = [],
        array $attachments = [],
    ): bool {
        if (!$this->configured() || !$this->wants($type)) {
            return false;
        }
        if ($this->multi() && $this->brain() === null) {
            Log::warning("clbrain: event {$externalId} not queued: this app has several brains; record through Brain::forOrg() or Brain::to()");

            return false;
        }
        try {
            $event = Event::make($this->source(), $externalId, $text, $time, $thread, $author, $refs, $attachments);
        } catch (\InvalidArgumentException $e) {
            Log::warning("clbrain: event {$externalId} not queued: {$e->getMessage()}");

            return false;
        }

        return $this->queue($event);
    }

    /** Queues an envelope built elsewhere (e.g. CLBrain\Event::make). Same rules as record(). */
    public function queue(array $event): bool
    {
        if (!$this->configured()) {
            return false;
        }
        try {
            Event::check($event);
            $now = gmdate('Y-m-d H:i:s');
            $row = [
                'external_id' => $event['external_id'],
                'body'        => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'status'      => 'pending',
                'attempts'    => 0,
                'next_at'     => $now,
                'created_at'  => $now,
            ] + ($this->brain() !== null ? ['brain' => $this->brain()] : []);
            $conn = $this->connection();
            // insertOrIgnore: the same event recorded twice (a retried request) is already queued.
            // Inside the app's transaction it runs in a savepoint, so a failed insert can't abort
            // the app's own work (Postgres aborts the whole transaction on any error otherwise).
            $insert = fn () => $conn->table(Outbox::TABLE)->insertOrIgnore($row);
            $conn->transactionLevel() > 0 ? $conn->transaction($insert) : $insert();
        } catch (\Throwable $e) {
            Log::warning('clbrain: could not queue ' . ($event['external_id'] ?? '?') . ': ' . $e->getMessage());

            return false;
        }
        if (($this->config['send_after_commit'] ?? false) && $this->enabled()) {
            try {
                SendOutbox::dispatch()->onQueue($this->config['queue'] ?? null)->afterCommit();
            } catch (\Throwable $e) {
                Log::warning('clbrain: could not queue a send: ' . $e->getMessage()); // the scheduler still sends it
            }
        }

        return true;
    }

    /** `<source>:<type>/<id>`, the ref format every app uses (`commy:order/1234`). */
    public function ref(string $type, string|int $id): string
    {
        return "{$this->source()}:{$type}/{$id}";
    }

    /** A link to the record a ref names, from config `clbrain.links`. null when unknown. */
    public function url(string $ref): ?string
    {
        if (!preg_match('#^([a-z0-9-]+):([a-z0-9_-]+)/(.+)$#i', $ref, $m) || $m[1] !== $this->source()) {
            return null;
        }
        $pattern = $this->config['links'][$m[2]] ?? null;
        if (!$pattern) {
            return null;
        }
        $path = str_replace('{id}', rawurlencode($m[3]), $pattern);

        return preg_match('#^https?://#', $path) ? $path : rtrim((string) config('app.url'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * The author block for a staff member. The Clauth user id (`clauth_sub`, SPEC §15.7) is what
     * matches the same person across apps; without it the name alone is sent.
     */
    public function staff(?object $user, string $nameField = 'name', string $clauthField = 'clauth_sub'): ?array
    {
        if (!$user) {
            return null;
        }
        $sub = $user->{$clauthField} ?? null;

        return array_filter([
            'name' => (string) ($user->{$nameField} ?? ''),
            'role' => 'staff',
            'id'   => $sub ? "clauth:user/{$sub}" : null,
        ]);
    }

    /** The plain-PHP outbox on the configured connection (flush, stats, stuck, retry, prune). */
    public function outbox(): Outbox
    {
        return new Outbox($this->pdo(), Outbox::TABLE, $this->brain());
    }

    /** The PDO of the outbox's connection. */
    public function pdo(): \PDO
    {
        return $this->connection()->getPdo();
    }

    public function client(): Client
    {
        return new Client((string) ($this->config['url'] ?? ''), $this->source(), (string) ($this->config['secret'] ?? ''), 15, $this->transport);
    }

    /**
     * Replaces the HTTP call (tests): fn (string $url, array $headers, string $body): [int $status, string $body].
     * null puts the real one back.
     */
    public function useTransport(?callable $transport): void
    {
        $this->transport = $transport;
    }

    /**
     * Read questions (SPEC §15.7), for a "Brain" panel. Each returns the brain's answer as an array,
     * or null when there is no brain, it is down or it refused (readError() says why). Never throws.
     */
    public function about(string $ref, int $limit = 50): ?array
    {
        return $this->read(fn (Reader $r) => $r->about($ref, $limit));
    }

    public function page(string $name, int $limit = 20): ?array
    {
        return $this->read(fn (Reader $r) => $r->page($name, $limit));
    }

    /** @param array{entity?:string,from?:string,to?:string,limit?:int} $q */
    public function timeline(array $q = []): ?array
    {
        return $this->read(fn (Reader $r) => $r->timeline($q));
    }

    public function digest(?string $date = null, int $limit = 100): ?array
    {
        return $this->read(fn (Reader $r) => $r->digest($date, $limit));
    }

    public function recall(string $query, int $limit = 10): ?array
    {
        return $this->read(fn (Reader $r) => $r->recall($query, $limit));
    }

    /** AI answer with citations; spends model credits; only when the brain server allows it. */
    public function ask(string $question): ?array
    {
        return $this->read(fn (Reader $r) => $r->ask($question));
    }

    public function readError(): string
    {
        return $this->readError;
    }

    private string $readError = '';

    private function read(callable $fn): ?array
    {
        if (!$this->configured()) {
            $this->readError = 'CLBRAIN_URL is not set';

            return null;
        }
        try {
            $reader = new Reader((string) $this->config['url'], $this->source(), (string) ($this->config['secret'] ?? ''), (int) ($this->config['read_timeout'] ?? 10), $this->readTransport);
            $out = $fn($reader);
            $this->readError = $reader->lastError();
        } catch (\Throwable $e) {
            $this->readError = $e->getMessage();
            $out = null;
        }
        if ($out === null && $this->readError !== '') {
            Log::info('clbrain: read failed: ' . $this->readError);
        }

        return $out;
    }

    /** Replaces the read HTTP call (tests): fn (string $method, string $url, array $headers, string $body): [status, body]. */
    public function useReadTransport(?callable $transport): void
    {
        $this->readTransport = $transport;
    }

    /** Settings in the shape clbrain/php's Sender reads (it can't see Laravel's cached config). */
    public function env(): array
    {
        return [
            'CLBRAIN_URL'     => (string) ($this->config['url'] ?? ''),
            'CLBRAIN_SOURCE'  => $this->source(),
            'CLBRAIN_SECRET'  => (string) ($this->config['secret'] ?? ''),
            'CLBRAIN_ENABLED' => $this->enabled() ? 'true' : 'false',
            'CLBRAIN_BRAIN'   => (string) $this->brain(),
            'CLBRAIN_PACKAGE' => 'clbrain/laravel',
            'CLBRAIN_PACKAGE_VERSION' => self::VERSION,
            'CLBRAIN_HEARTBEAT' => ($this->config['heartbeat'] ?? true) ? 'on' : 'off',
        ];
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    private function connection(): Connection
    {
        return $this->db->connection($this->config['connection'] ?? null);
    }
}
