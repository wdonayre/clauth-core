<?php
declare(strict_types=1);

namespace CLBrain;

use PDO;

/**
 * The app's side of the feed (SPEC §15.7): events are written to a `clbrain_outbox` table
 * on the app's own database connection, inside the same transaction as the order or sale
 * they describe, and a separate sender (cron, every minute) posts them to the brain.
 *
 * - The brain being down never breaks the app: record() never throws, and the row waits.
 * - Nothing is lost: a row stays `pending` until the brain answers saved or duplicate.
 * - Nothing doubles: the brain is idempotent on source + external_id, and so is this table.
 * - Retries back off (30 s, 1 min, 2 min … up to 1 h). A body the brain refuses as bad
 *   (400, 413) is marked `failed` and reported, never retried.
 *
 * Times in the table are UTC (`Y-m-d H:i:s`), whatever the app's time zone.
 * Works on MySQL/MariaDB and SQLite. On Postgres a failed insert aborts the surrounding
 * transaction, so there record() must run in a savepoint (not handled here yet).
 *
 * One app, several brains (0.2.1): an app that serves several organizations (Xpenses: one
 * brain per company) gives each Outbox a `brain` (the brain's org slug). Its rows carry that
 * slug in the `brain` column and flush/stats/stuck only see them, so each brain's rows go to
 * its own URL with its own secret. Without a brain the Outbox is the whole table, as before,
 * and never names the column (tables made before 0.2.1 keep working).
 */
final class Outbox
{
    public const TABLE = 'clbrain_outbox';
    private const MAX_BACKOFF_S = 3600;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $table = self::TABLE,
        private readonly ?string $brain = null,
    ) {
    }

    /** The brain (org slug) this outbox is scoped to; null = the whole table. */
    public function brain(): ?string
    {
        return $this->brain;
    }

    /** `AND brain = ?` and its value when scoped, nothing otherwise. */
    private function scope(): array
    {
        return $this->brain === null ? ['', []] : [' AND brain = ?', [$this->brain]];
    }

    /** CREATE TABLE for this connection's driver (also in schema/*.sql). */
    public function createTable(): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../schema/' . ($this->driver() === 'sqlite' ? 'sqlite' : 'mysql') . '.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $this->pdo->exec(str_replace(self::TABLE, $this->table, $stmt));
        }
    }

    /**
     * Queues one event (an array from Event::make). Returns false, and logs, if it could
     * not be written: the caller's own work must go on either way.
     */
    public function record(array $event): bool
    {
        try {
            Event::check($event);
            $body = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $now = gmdate('Y-m-d H:i:s');
            if ($this->brain === null) {
                $stmt = $this->pdo->prepare(
                    "INSERT INTO {$this->table} (external_id, body, status, attempts, next_at, created_at)
                     VALUES (?, ?, 'pending', 0, ?, ?)"
                );
                $stmt->execute([$event['external_id'], $body, $now, $now]);
            } else {
                $stmt = $this->pdo->prepare(
                    "INSERT INTO {$this->table} (brain, external_id, body, status, attempts, next_at, created_at)
                     VALUES (?, ?, ?, 'pending', 0, ?, ?)"
                );
                $stmt->execute([$this->brain, $event['external_id'], $body, $now, $now]);
            }

            return true;
        } catch (\PDOException $e) {
            // Same event recorded twice (a retried request in the app): already queued.
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                return true;
            }
            error_log('clbrain outbox: could not queue ' . ($event['external_id'] ?? '?') . ': ' . $e->getMessage());

            return false;
        } catch (\Throwable $e) {
            error_log('clbrain outbox: could not queue ' . ($event['external_id'] ?? '?') . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Sends due rows, oldest first. Stops early when the brain can't be reached, so a down
     * brain costs one try per run, not one per row.
     *
     * @return array{sent:int, duplicate:int, retry:int, failed:int, stopped:bool}
     */
    public function flush(Client $client, int $limit = 100, ?int $now = null): array
    {
        // A long run must sign each send with the real time: the brain refuses a signature more
        // than 5 minutes old, and a backlog of slow saves can take longer than that. A given
        // `now` (tests) freezes the clock.
        $frozen = $now !== null;
        $now ??= time();
        $out = ['sent' => 0, 'duplicate' => 0, 'retry' => 0, 'failed' => 0, 'stopped' => false];
        [$and, $args] = $this->scope();
        $stmt = $this->pdo->prepare(
            "SELECT id, external_id, body, attempts FROM {$this->table}
              WHERE status = 'pending' AND next_at <= ?{$and} ORDER BY id LIMIT " . max(1, $limit)
        );
        $stmt->execute([gmdate('Y-m-d H:i:s', $now), ...$args]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!$frozen) {
                $now = time();
            }
            $r = $client->post((string) $row['body'], $now);
            $status = $r['status'];
            $answer = $r['body']['status'] ?? null;
            if (($status === 201 || $status === 200) && in_array($answer, ['saved', 'duplicate'], true)) {
                $this->mark((int) $row['id'], 'sent', (int) $row['attempts'] + 1, null, null, $now);
                $out[$answer === 'saved' ? 'sent' : 'duplicate']++;
                continue;
            }
            $error = substr(trim(($status ? "HTTP {$status}: " : '') . ($r['body']['error'] ?? $r['raw'])), 0, 500);
            // 423 = paused on the brain's Platform tab (0.3.0): hold everything, try again in a minute,
            // and don't count it as a failed try (no growing back-off), so resuming sends at once.
            if ($status === 423) {
                $this->mark((int) $row['id'], 'pending', (int) $row['attempts'], $error, $now + 60, $now);
                $out['retry']++;
                $out['stopped'] = true;
                break;
            }
            $attempts = (int) $row['attempts'] + 1;
            if ($status === 400 || $status === 413) {
                $this->mark((int) $row['id'], 'failed', $attempts, $error, null, $now);
                $out['failed']++;
                continue;
            }
            $delay = min(self::MAX_BACKOFF_S, 30 * (2 ** min($attempts - 1, 10)));
            $this->mark((int) $row['id'], 'pending', $attempts, $error, $now + $delay, $now);
            $out['retry']++;
            if ($status === 0 || $status >= 500) {
                $out['stopped'] = true;
                break;
            }
        }

        return $out;
    }

    private function mark(int $id, string $status, int $attempts, ?string $error, ?int $nextAt, int $now): void
    {
        $this->pdo->prepare(
            "UPDATE {$this->table}
                SET status = ?, attempts = ?, last_error = ?, next_at = COALESCE(?, next_at),
                    sent_at = CASE WHEN ? = 'sent' THEN ? ELSE sent_at END
              WHERE id = ?"
        )->execute([
            $status, $attempts, $error,
            $nextAt === null ? null : gmdate('Y-m-d H:i:s', $nextAt),
            $status, gmdate('Y-m-d H:i:s', $now), $id,
        ]);
    }

    /** @return array{pending:int, sent:int, failed:int, oldest_pending:?string, last_sent:?string} */
    public function stats(): array
    {
        $out = ['pending' => 0, 'sent' => 0, 'failed' => 0, 'oldest_pending' => null, 'last_sent' => null];
        [$and, $args] = $this->scope();
        $counts = $this->pdo->prepare("SELECT status, COUNT(*) AS n FROM {$this->table} WHERE 1 = 1{$and} GROUP BY status");
        $counts->execute($args);
        foreach ($counts->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        $oldest = $this->pdo->prepare("SELECT MIN(created_at) FROM {$this->table} WHERE status = 'pending'{$and}");
        $oldest->execute($args);
        $out['oldest_pending'] = $oldest->fetchColumn() ?: null;
        $last = $this->pdo->prepare("SELECT MAX(sent_at) FROM {$this->table} WHERE status = 'sent'{$and}");
        $last->execute($args);
        $out['last_sent'] = $last->fetchColumn() ?: null;

        return $out;
    }

    /**
     * Rows not delivered after `hours`: pending ones still retrying, and failed ones.
     * For the daily report; an empty list means everything reached the brain.
     *
     * @return list<array{id:int, external_id:string, status:string, attempts:int, last_error:?string, created_at:string}>
     */
    public function stuck(int $hours = 24, ?int $now = null): array
    {
        $cut = gmdate('Y-m-d H:i:s', ($now ?? time()) - $hours * 3600);
        [$and, $args] = $this->scope();
        $stmt = $this->pdo->prepare(
            "SELECT id, external_id, status, attempts, last_error, created_at FROM {$this->table}
              WHERE ((status = 'pending' AND created_at < ?) OR status = 'failed'){$and} ORDER BY id"
        );
        $stmt->execute([$cut, ...$args]);

        return array_map(fn ($r) => ['id' => (int) $r['id'], 'attempts' => (int) $r['attempts']] + $r, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Sends a failed row again (after the cause is fixed). */
    public function retry(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->table} SET status = 'pending', next_at = ? WHERE id = ? AND status <> 'sent'" . $this->scope()[0]
        );
        $stmt->execute([gmdate('Y-m-d H:i:s'), $id, ...$this->scope()[1]]);

        return $stmt->rowCount() > 0;
    }

    /** Deletes delivered rows older than `days` (kept a while so outbox and brain counts can be compared). */
    public function prune(int $days = 30, ?int $now = null): int
    {
        [$and, $args] = $this->scope();
        $stmt = $this->pdo->prepare("DELETE FROM {$this->table} WHERE status = 'sent' AND sent_at < ?{$and}");
        $stmt->execute([gmdate('Y-m-d H:i:s', ($now ?? time()) - $days * 86400), ...$args]);

        return $stmt->rowCount();
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }
}
