<?php
declare(strict_types=1);

namespace CLBrain;

/**
 * Sends one signed event to `clbrain serve`.
 *
 * Signature (same scheme as the server, src/feed.ts):
 *   X-CLBrain-Source:    <source>
 *   X-CLBrain-Timestamp: <unix seconds>
 *   X-CLBrain-Signature: sha256=<hex HMAC-SHA256("<timestamp>.<body>", secret)>
 *
 * `url` is the brain's events endpoint, e.g. http://127.0.0.1:8787/v1/orgs/alab-apparel/events.
 * Apps normally don't call this directly: Outbox::record() + Outbox::flush() do.
 */
final class Client
{
    /** This package's version, sent in heartbeats (clbrain/php). */
    public const VERSION = '0.3.0';

    /** @var (callable(string,array,string):array{0:int,1:string})|null */
    private $transport;

    public function __construct(
        private readonly string $url,
        private readonly string $source,
        private readonly string $secret,
        private readonly int $timeout = 15,
        ?callable $transport = null,
    ) {
        if ($url === '' || $secret === '') {
            throw new \InvalidArgumentException('clbrain: CLBRAIN_URL and CLBRAIN_SECRET are needed to send');
        }
        $this->transport = $transport;
    }

    /** From CLBRAIN_URL, CLBRAIN_SOURCE, CLBRAIN_SECRET (getenv or a given array). */
    public static function fromEnv(?array $env = null): self
    {
        $get = fn (string $k) => (string) ($env[$k] ?? getenv($k) ?: '');

        return new self($get('CLBRAIN_URL'), $get('CLBRAIN_SOURCE'), $get('CLBRAIN_SECRET'));
    }

    public function source(): string
    {
        return $this->source;
    }

    public static function sign(string $secret, int $ts, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret);
    }

    /**
     * Posts an already-encoded event body. Never throws for HTTP answers; a network
     * failure comes back as status 0 with the error as the body.
     *
     * @return array{status:int, body:array<string,mixed>|null, raw:string}
     */
    public function post(string $body, ?int $now = null): array
    {
        $ts = $now ?? time();
        $headers = [
            'Content-Type: application/json',
            'X-CLBrain-Source: ' . $this->source,
            'X-CLBrain-Timestamp: ' . $ts,
            'X-CLBrain-Signature: ' . self::sign($this->secret, $ts, $body),
        ];
        [$status, $raw] = $this->transport
            ? ($this->transport)($this->url, $headers, $body)
            : $this->curl($headers, $body);
        $decoded = json_decode($raw, true);

        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : null, 'raw' => $raw];
    }

    /**
     * Heartbeat (0.3.0): package version + outbox counts, signed like an event, to the brain's
     * `…/heartbeat` (the events URL with `/events` swapped). Old brains answer 404; that is fine.
     *
     * @return array{status:int, body:array<string,mixed>|null, raw:string}
     */
    public function heartbeat(array $info, ?int $now = null): array
    {
        $url = preg_replace('#/events$#', '/heartbeat', $this->url);
        $body = json_encode($info, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $ts = $now ?? time();
        $headers = [
            'Content-Type: application/json',
            'X-CLBrain-Source: ' . $this->source,
            'X-CLBrain-Timestamp: ' . $ts,
            'X-CLBrain-Signature: ' . self::sign($this->secret, $ts, $body),
        ];
        [$status, $raw] = $this->transport ? ($this->transport)($url, $headers, $body) : $this->curl($headers, $body, $url);
        $decoded = json_decode($raw, true);

        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : null, 'raw' => $raw];
    }

    /** @return array{0:int,1:string} */
    private function curl(array $headers, string $body, ?string $url = null): array
    {
        $ch = curl_init($url ?? $this->url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $this->timeout,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return $raw === false ? [0, $err ?: 'no answer'] : [$status, (string) $raw];
    }
}
