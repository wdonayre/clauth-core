<?php
declare(strict_types=1);

namespace CLBrain\Laravel\Console;

use CLBrain\Laravel\Brain;
use CLBrain\Sender;
use Illuminate\Console\Command;

/**
 * php artisan clbrain send          send due events (scheduler: every minute)
 * php artisan clbrain status        pending, sent, failed, oldest pending
 * php artisan clbrain stuck [hours] not delivered after 24 h (scheduler: daily; exit 1 if any)
 * php artisan clbrain retry <id>    send a refused row again
 * php artisan clbrain prune [days]  delete delivered rows older than 30 days (scheduler: weekly)
 *
 * The same commands as clbrain/php's bin script, so the support playbook is one page for both.
 */
final class ClbrainCommand extends Command
{
    protected $signature = 'clbrain {action=send : send, status, stuck, retry or prune} {arg? : hours (stuck), row id (retry) or days (prune)} {--brain= : one brain of a several-brains app (send, status, stuck)}';

    protected $description = "Send this app's events to its CLBrain brain, or report on the outbox";

    public function handle(Brain $brain): int
    {
        $action = (string) $this->argument('action');
        // Several brains (0.2.1): send, status and stuck run once per brain with its own URL and
        // secret; retry and prune work on the whole table (row ids are unique across brains).
        if ($brain->multi() && in_array($action, ['send', 'status', 'stuck'], true)) {
            $slugs = $this->option('brain') ? [(string) $this->option('brain')] : $brain->brains();
            if (!$slugs) {
                $this->line('clbrain: no brain has a URL and secret yet; nothing to do.');

                return self::SUCCESS;
            }
            $code = self::SUCCESS;
            foreach ($slugs as $slug) {
                $this->line("[{$slug}]");
                $code = max($code, $this->run1($brain->to($slug), $action));
            }

            return $code;
        }

        return $this->run1($brain, $action);
    }

    private function run1(Brain $brain, string $action): int
    {
        if ($action === 'send' && !$brain->configured()) {
            $this->line('clbrain: CLBRAIN_URL is not set; nothing to send to.');

            return self::SUCCESS;
        }
        $arg = $this->argument('arg') ?? match ($action) {
            'stuck' => (string) $brain->config('stuck_hours', 24),
            'prune' => (string) $brain->config('keep_days', 30),
            default => null,
        };
        $argv = array_values(array_filter(['artisan', $action, $arg], fn ($v) => $v !== null));
        $out = fopen('php://memory', 'w+');
        $code = Sender::main($brain->pdo(), $argv, $brain->env(), $action === 'send' ? $brain->client() : null, $out, $brain->brain());
        rewind($out);
        $text = trim((string) stream_get_contents($out));
        fclose($out);
        if ($text !== '') {
            $this->line($text);
        }

        return $code;
    }
}
