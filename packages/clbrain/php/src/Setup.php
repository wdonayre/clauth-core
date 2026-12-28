<?php
declare(strict_types=1);

namespace CLBrain;

/**
 * The setup call (0.3.0, PLATFORM-PLAN P6): the CLBrain Platform tab sends an app its settings
 * (`POST /clbrain/setup`) and reads the app's own accounts (`GET /clbrain/accounts`), so installing
 * an app for an organization needs no copying of env lines.
 *
 * Both are signed with the app's setup key (`CLBRAIN_SETUP_KEY`, made by `clbrain platform link <app>`):
 *   X-CLBrain-Timestamp: <unix seconds>   (within 5 minutes)
 *   X-CLBrain-Signature: sha256=<hex HMAC-SHA256("<ts>.<METHOD> <path>\n<body>", key)>
 *
 * The setup body: {brain, url, source, secret, accounts: [ids], enabled}. `url` is the brain server
 * (http://127.0.0.1:8787); the events URL is `<url>/v1/orgs/<brain>/events`.
 *
 * Framework-free: clbrain/laravel wires it to routes and a settings table; a plain-PHP app calls
 * Setup::handle() from its own route and saves the settings where it keeps its config.
 */
final class Setup
{
    public const MAX_SKEW_S = 300;

    public static function sign(string $key, string $ts, string $method, string $path, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $ts . '.' . strtoupper($method) . ' ' . $path . "\n" . $body, $key);
    }

    /** null when the request is signed with the key within the time window, else why not. */
    public static function verify(string $key, string $method, string $path, string $body, ?string $ts, ?string $sig, ?int $now = null): ?string
    {
        if (strlen($key) < 32) {
            return 'setup is not switched on in this app (CLBRAIN_SETUP_KEY not set)';
        }
        if (!$ts || !$sig) {
            return 'missing X-CLBrain-Timestamp or X-CLBrain-Signature';
        }
        if (!ctype_digit($ts) || abs(($now ?? time()) - (int) $ts) > self::MAX_SKEW_S) {
            return 'timestamp missing or more than 5 minutes off';
        }

        return hash_equals(self::sign($key, $ts, $method, $path, $body), $sig) ? null : 'bad signature';
    }

    /**
     * Checks and normalises a setup body.
     *
     * @return array{brain:string, url:string, source:string, secret:string, accounts:list<string>, enabled:bool}
     */
    public static function settings(array $b): array
    {
        $brain = (string) ($b['brain'] ?? '');
        $source = (string) ($b['source'] ?? '');
        $url = rtrim((string) ($b['url'] ?? ''), '/');
        $secret = (string) ($b['secret'] ?? '');
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/', $brain) || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/', $source)) {
            throw new \InvalidArgumentException('brain and source must be lowercase slugs');
        }
        if (!preg_match('#^https?://#', $url) || strlen($secret) < 32) {
            throw new \InvalidArgumentException('url must be http(s) and secret at least 32 characters');
        }
        $accounts = array_values(array_filter(array_map(fn ($a) => trim((string) $a), (array) ($b['accounts'] ?? [])), fn ($a) => $a !== ''));

        return ['brain' => $brain, 'url' => $url, 'source' => $source, 'secret' => $secret, 'accounts' => $accounts, 'enabled' => ($b['enabled'] ?? true) !== false];
    }

    /**
     * One request in, [status, answer] out. `$save(settings)` stores the settings (return a message or
     * null); `$accounts()` lists the app's own accounts as [['id'=>…, 'name'=>…, 'brain'=>slug|null], …].
     *
     * @param callable(array):(?string) $save
     * @param callable():list<array{id:string|int,name:string,brain?:?string}> $accounts
     * @return array{0:int,1:array<string,mixed>}
     */
    public static function handle(string $key, string $method, string $path, string $body, ?string $ts, ?string $sig, callable $save, callable $accounts, ?int $now = null): array
    {
        if ($why = self::verify($key, $method, $path, $body, $ts, $sig, $now)) {
            return [401, ['error' => $why]];
        }
        try {
            if (strtoupper($method) === 'GET' && str_ends_with($path, '/clbrain/accounts')) {
                return [200, ['accounts' => array_values($accounts())]];
            }
            if (strtoupper($method) === 'POST' && str_ends_with($path, '/clbrain/setup')) {
                $b = json_decode($body, true);
                if (!is_array($b)) {
                    return [400, ['error' => 'body is not a JSON object']];
                }
                $msg = $save(self::settings($b));

                return [200, ['ok' => true, 'message' => $msg ?? 'Settings saved; sending starts within a minute.']];
            }
        } catch (\InvalidArgumentException $e) {
            return [400, ['error' => $e->getMessage()]];
        }

        return [404, ['error' => 'not found']];
    }
}
