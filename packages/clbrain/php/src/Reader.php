<?php
declare(strict_types=1);

namespace CLBrain;

/**
 * Read questions to the brain (SPEC §15.7), for an app's "Brain" panel. Same secret as sending.
 *
 *   $r = Reader::fromEnv();
 *   $r->about('commy:order/1042');   // events about this record + the pages they were filed into
 *   $r->page('Mia');                 // one page: summary, open facts, latest events
 *   $r->digest('2026-12-27');        // the day's events and counts per app
 *   $r->recall('ube cakes for Mia'); // search, no model
 *   $r->ask('What does Mia usually order?'); // AI answer: only if the server runs with --allow-ask
 *
 * Signature: X-CLBrain-Signature = sha256=HMAC("<ts>.<METHOD> <path?query>\n<body>", secret), so a
 * signed read can't be replayed as another question. Answers are arrays; any failure (brain down,
 * refused, not found) returns null and lastError() says why. A panel must never break the page.
 */
final class Reader
{
    /** @var (callable(string,string,array,string):array{0:int,1:string})|null */
    private $transport;
    private string $error = '';
    private int $status = 0;

    /**
     * @param string $base the brain's org URL, e.g. http://127.0.0.1:8787/v1/orgs/alab-apparel
     *                     (CLBRAIN_URL with the trailing /events also works)
     */
    public function __construct(
        private string $base,
        private readonly string $source,
        private readonly string $secret,
        private readonly int $timeout = 10,
        ?callable $transport = null,
    ) {
        $this->base = (string) preg_replace('#/events/?$#', '', rtrim($base, '/'));
        if ($this->base === '' || $secret === '') {
            throw new \InvalidArgumentException('clbrain: CLBRAIN_URL and CLBRAIN_SECRET are needed to read');
        }
        $this->transport = $transport;
    }

    public static function fromEnv(?array $env = null): self
    {
        $get = fn (string $k) => (string) ($env[$k] ?? getenv($k) ?: '');

        return new self($get('CLBRAIN_URL'), $get('CLBRAIN_SOURCE'), $get('CLBRAIN_SECRET'));
    }

    public static function payload(string $method, string $pathAndQuery, string $body): string
    {
        return strtoupper($method) . ' ' . $pathAndQuery . "\n" . $body;
    }

    public function about(string $ref, int $limit = 50): ?array
    {
        return $this->get('about', ['ref' => $ref, 'limit' => $limit]);
    }

    public function page(string $name, int $limit = 20): ?array
    {
        return $this->get('page', ['name' => $name, 'limit' => $limit]);
    }

    /** @param array{entity?:string,from?:string,to?:string,limit?:int} $q */
    public function timeline(array $q = []): ?array
    {
        return $this->get('timeline', $q);
    }

    public function digest(?string $date = null, int $limit = 100): ?array
    {
        return $this->get('digest', array_filter(['date' => $date, 'limit' => $limit], fn ($v) => $v !== null));
    }

    public function recall(string $query, int $limit = 10): ?array
    {
        return $this->post('recall', ['query' => $query, 'limit' => $limit]);
    }

    /** An AI answer with citations. Spends the brain's model credits; off unless the server allows it. */
    public function ask(string $question): ?array
    {
        return $this->post('ask', ['question' => $question]);
    }

    public function lastError(): string
    {
        return $this->error;
    }

    /** HTTP status of the last call (0 = no answer). */
    public function lastStatus(): int
    {
        return $this->status;
    }

    private function get(string $action, array $q): ?array
    {
        $query = $q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '';

        return $this->call('GET', $action . $query, '');
    }

    private function post(string $action, array $body): ?array
    {
        return $this->call('POST', $action, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function call(string $method, string $rest, string $body): ?array
    {
        $url = $this->base . '/' . $rest;
        $pathAndQuery = (string) parse_url($url, PHP_URL_PATH) . (($q = parse_url($url, PHP_URL_QUERY)) ? '?' . $q : '');
        $ts = time();
        $headers = [
            'Content-Type: application/json',
            'X-CLBrain-Source: ' . $this->source,
            'X-CLBrain-Timestamp: ' . $ts,
            'X-CLBrain-Signature: ' . Client::sign($this->secret, $ts, self::payload($method, $pathAndQuery, $body)),
        ];
        try {
            [$status, $raw] = $this->transport ? ($this->transport)($method, $url, $headers, $body) : $this->curl($method, $url, $headers, $body);
        } catch (\Throwable $e) {
            [$status, $raw] = [0, $e->getMessage()];
        }
        $this->status = $status;
        $json = json_decode($raw, true);
        if ($status === 200 && is_array($json)) {
            $this->error = '';

            return $json;
        }
        $this->error = ($status ? "HTTP {$status}: " : '') . (is_array($json) ? (string) ($json['error'] ?? 'error') : substr(trim($raw), 0, 300));

        return null;
    }

    /** @return array{0:int,1:string} */
    private function curl(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => $this->timeout,
        ] + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return $raw === false ? [0, $err ?: 'no answer'] : [$status, (string) $raw];
    }
}
