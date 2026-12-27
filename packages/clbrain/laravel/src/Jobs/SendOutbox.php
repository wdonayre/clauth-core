<?php
declare(strict_types=1);

namespace CLBrain\Laravel\Jobs;

use CLBrain\Laravel\Brain;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends due outbox rows right after an event is committed (config `send_after_commit`).
 * Unique, so a burst of events queues one send. A down brain costs one try; the row waits
 * for its backoff and the scheduler's `clbrain send` picks it up. Never fails the job:
 * retries are the outbox's business, not the queue's.
 */
final class SendOutbox implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $uniqueFor = 60;

    public function handle(Brain $brain): void
    {
        if (!$brain->configured() || !$brain->enabled()) {
            return;
        }
        if ($brain->multi()) {
            foreach ($brain->brains() as $slug) {
                $one = $brain->to($slug);
                $one->outbox()->flush($one->client(), 50);
            }

            return;
        }
        $brain->outbox()->flush($brain->client(), 50);
    }
}
