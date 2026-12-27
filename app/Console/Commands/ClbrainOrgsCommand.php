<?php

namespace App\Console\Commands;

use App\Services\BrainFeed;
use CLBrain\Sender;
use Illuminate\Console\Command;

/**
 * The CLBrain connector's commands, once per organization brain (config/clbrain.php, BrainFeed). Same actions as the
 * package's `clbrain` command, which Clauth doesn't use because it knows only one brain:
 *
 *   php artisan clbrain:orgs send            send due events, each brain with its own URL + secret (every minute)
 *   php artisan clbrain:orgs status          pending, sent, failed per brain
 *   php artisan clbrain:orgs stuck [hours]   not delivered after 24 h (daily; exit 1 if any)
 *   php artisan clbrain:orgs retry <id> --brain=<slug>
 *   php artisan clbrain:orgs prune [days]    delete delivered rows older than 30 days (weekly)
 */
class ClbrainOrgsCommand extends Command
{
    protected $signature = 'clbrain:orgs {action=send : send, status, stuck, retry or prune} {arg? : hours (stuck), row id (retry) or days (prune)} {--brain= : only this brain}';

    protected $description = "Send Clauth's events to each organization's CLBrain brain, or report on the outbox";

    public function handle(): int
    {
        if (! BrainFeed::on()) {
            $this->line('clbrain: CLBRAIN_URL is not set; the connector is off.');

            return self::SUCCESS;
        }
        $action = (string) $this->argument('action');
        $brains = BrainFeed::brains();
        if ($only = $this->option('brain')) {
            $brains = array_values(array_intersect($brains, [$only]));
        }
        if (! $brains) {
            $this->line('clbrain: no organization is mapped to a brain (CLBRAIN_ORGS).');

            return self::SUCCESS;
        }
        $arg = $this->argument('arg') ?? match ($action) {
            'stuck' => (string) config('clbrain.stuck_hours', 24),
            'prune' => (string) config('clbrain.keep_days', 30),
            default => null,
        };
        $code = self::SUCCESS;
        foreach ($brains as $slug) {
            $brain = BrainFeed::brain($slug);
            if ($action === 'send' && BrainFeed::secret($slug) === '') {
                $this->warn("clbrain [{$slug}]: no secret (CLBRAIN_SECRET_".strtoupper(str_replace('-', '_', $slug)).'); events stay queued.');

                continue;
            }
            $out = fopen('php://memory', 'w+');
            $argv = array_values(array_filter(['artisan', $action, $arg], fn ($v) => $v !== null));
            $code = max($code, Sender::main($brain->pdo(), $argv, $brain->env(), $action === 'send' ? $brain->client() : null, $out));
            rewind($out);
            $text = trim((string) stream_get_contents($out));
            fclose($out);
            if ($text !== '') {
                $this->line("[{$slug}] ".$text);
            }
        }

        return $code;
    }
}
