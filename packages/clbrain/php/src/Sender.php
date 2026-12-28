<?php
declare(strict_types=1);

namespace CLBrain;

use PDO;

/**
 * The command an app's cron runs. The app's own script only opens its database and hands
 * the PDO over:
 *
 *   <?php  // bin/clbrain.php
 *   require __DIR__ . '/../vendor/autoload.php';
 *   exit(CLBrain\Sender::main(new PDO(...), $argv));
 *
 *   php bin/clbrain.php send       send due events (cron: every minute)
 *   php bin/clbrain.php status     counts: pending, sent, failed, oldest pending
 *   php bin/clbrain.php stuck      undelivered after 24 h (cron: daily; exits 1 if any)
 *   php bin/clbrain.php retry <id> send a failed row again
 *   php bin/clbrain.php prune      delete delivered rows older than 30 days
 *
 * Settings from the environment (or the array given): CLBRAIN_URL, CLBRAIN_SOURCE,
 * CLBRAIN_SECRET, CLBRAIN_ENABLED (false = keep queueing, send nothing), CLBRAIN_BRAIN (optional:
 * only this brain's rows of a shared outbox), CLBRAIN_HEARTBEAT (off = no heartbeat, 0.3.0).
 *
 * `$brain` (0.2.1): only that brain's rows (Outbox scoped to an org slug), for apps that feed
 * several brains; the caller passes that brain's URL and secret in `$env` / `$client`.
 */
final class Sender
{
    public static function enabled(?array $env = null): bool
    {
        $v = strtolower((string) ($env['CLBRAIN_ENABLED'] ?? getenv('CLBRAIN_ENABLED') ?: 'true'));

        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    /** True when the app has a brain to send to at all (URL set). Apps skip record() otherwise. */
    public static function configured(?array $env = null): bool
    {
        return (string) ($env['CLBRAIN_URL'] ?? getenv('CLBRAIN_URL') ?: '') !== '';
    }

    /** Seconds between heartbeats (0.3.0). */
    public const BEAT_EVERY_S = 900;

    /**
     * Sends a heartbeat at most every 15 minutes (a stamp file next to the lock): package, version and
     * outbox counts, so the brain's Platform tab sees which version runs and whether events pile up.
     * Never fails the send. CLBRAIN_PACKAGE / CLBRAIN_PACKAGE_VERSION let clbrain/laravel name itself.
     */
    private static function beat(Outbox $box, Client $client, ?array $env, ?string $brain, string $src, string $who, bool $sent): void
    {
        if (in_array(strtolower((string) ($env['CLBRAIN_HEARTBEAT'] ?? getenv('CLBRAIN_HEARTBEAT') ?: 'on')), ['0', 'false', 'off', 'no'], true)) {
            return;
        }
        try {
            $stamp = sys_get_temp_dir() . '/clbrain-beat-' . md5((string) ($env['CLBRAIN_URL'] ?? getenv('CLBRAIN_URL')) . '|' . $brain . '|' . $src . '|' . $who);
            $last = is_file($stamp) ? (int) @file_get_contents($stamp) : 0;
            if (time() - $last < self::BEAT_EVERY_S) {
                return;
            }
            @file_put_contents($stamp, (string) time());
            $s = $box->stats();
            $client->heartbeat([
                'package' => (string) ($env['CLBRAIN_PACKAGE'] ?? '') ?: 'clbrain/php',
                'version' => (string) ($env['CLBRAIN_PACKAGE_VERSION'] ?? '') ?: Client::VERSION,
                'outbox'  => ['pending' => (int) $s['pending'], 'failed' => (int) $s['failed'], 'last_sent' => $s['last_sent'] ?? null],
            ]);
        } catch (\Throwable) {
            // A heartbeat is only a report.
        }
    }

    /** @param list<string> $argv */
    public static function main(PDO $pdo, array $argv, ?array $env = null, ?Client $client = null, $out = null, ?string $brain = null): int
    {
        $out ??= STDOUT;
        $say = fn (string $s) => fwrite($out, $s . "\n");
        // A brain passed in, else CLBRAIN_BRAIN: only that brain's rows of a shared outbox.
        $brain ??= ((string) ($env['CLBRAIN_BRAIN'] ?? getenv('CLBRAIN_BRAIN') ?: '')) ?: null;
        $box = new Outbox($pdo, Outbox::TABLE, $brain);
        $cmd = $argv[1] ?? 'send';

        switch ($cmd) {
            case 'send':
                if (!self::enabled($env)) {
                    $say('clbrain: CLBRAIN_ENABLED is off; events stay queued.');
                    return 0;
                }
                // One sender at a time, or two cron runs would post the same rows.
                // Keyed by brain URL, source and OS user: two apps on one server feeding the same brain (Commy +
                // Messenger) each get their own lock file (one app could not open the other's file).
                $who = function_exists('posix_geteuid') ? (string) posix_geteuid() : get_current_user();
                $src = (string) ($env['CLBRAIN_SOURCE'] ?? getenv('CLBRAIN_SOURCE'));
                $lock = fopen(sys_get_temp_dir() . '/clbrain-send-' . md5((string) ($env['CLBRAIN_URL'] ?? getenv('CLBRAIN_URL')) . '|' . $brain . '|' . $src . '|' . $who) . '.lock', 'c');
                if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                    $say('clbrain: another sender is running.');
                    return 0;
                }
                $client ??= Client::fromEnv($env);
                $total = ['sent' => 0, 'duplicate' => 0, 'retry' => 0, 'failed' => 0];
                do {
                    $r = $box->flush($client, 100);
                    foreach ($total as $k => $_) {
                        $total[$k] += $r[$k];
                    }
                    $more = !$r['stopped'] && $r['sent'] + $r['duplicate'] + $r['failed'] === 100;
                } while ($more);
                self::beat($box, $client, $env, $brain, $src, $who, $total['sent'] > 0);
                flock($lock, LOCK_UN);
                if (array_sum($total) > 0) {
                    $say(sprintf('clbrain: %d sent, %d already there, %d to retry, %d refused%s',
                        $total['sent'], $total['duplicate'], $total['retry'], $total['failed'],
                        $r['stopped'] ? ' (brain not answering; stopped)' : ''));
                }
                return 0;

            case 'status':
                $s = $box->stats();
                $say(sprintf('pending %d, sent %d, failed %d%s, sending %s',
                    $s['pending'], $s['sent'], $s['failed'],
                    $s['oldest_pending'] ? ", oldest pending {$s['oldest_pending']} UTC" : '',
                    self::enabled($env) ? 'on' : 'off'));
                return 0;

            case 'stuck':
                $rows = $box->stuck((int) ($argv[2] ?? 24));
                if (!$rows) {
                    $say('clbrain: nothing stuck.');
                    return 0;
                }
                $say(sprintf('clbrain: %d event(s) not delivered:', count($rows)));
                foreach ($rows as $r) {
                    $say(sprintf('  #%d %s %s, %d tries, since %s UTC: %s',
                        $r['id'], $r['external_id'], $r['status'], $r['attempts'], $r['created_at'], $r['last_error'] ?? '-'));
                }
                return 1;

            case 'retry':
                $ok = $box->retry((int) ($argv[2] ?? 0));
                $say($ok ? 'clbrain: queued again.' : 'clbrain: no such undelivered row.');
                return $ok ? 0 : 1;

            case 'prune':
                $say(sprintf('clbrain: %d delivered row(s) removed.', $box->prune((int) ($argv[2] ?? 30))));
                return 0;
        }
        $say("clbrain: unknown command {$cmd} (send, status, stuck, retry <id>, prune)");

        return 2;
    }
}
