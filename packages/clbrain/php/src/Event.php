<?php
declare(strict_types=1);

namespace CLBrain;

/**
 * One thing that happened in an app, in the feed envelope `clbrain serve` takes (SPEC §15.2).
 *
 * Events, not records: say what happened in plain words a person would understand
 * ("Jam approved quote Q-0012 for DonJJang"), never whole rows, totals or balances the
 * brain would have to recompute. `external_id` is the app's own id for the event; the
 * same source + external_id is saved once, so a re-send never doubles it.
 */
final class Event
{
    public const ROLES = ['customer', 'staff', 'system'];

    /**
     * Builds and checks an envelope. Throws \InvalidArgumentException on anything the
     * server would refuse, so a bad event fails in the app, not silently in the outbox.
     *
     * @param array{name?:string,role?:string,id?:string}|null $author
     * @param list<string> $refs        links back, `app:type/id` (e.g. `alab-erp:order/12`)
     * @param list<string> $attachments URLs or storage keys, never file bytes
     * @return array<string,mixed>
     */
    public static function make(
        string $source,
        string $externalId,
        string $text,
        \DateTimeInterface|string|null $time = null,
        ?string $thread = null,
        ?array $author = null,
        array $refs = [],
        array $attachments = [],
    ): array {
        $time ??= new \DateTimeImmutable();
        $event = [
            'source'      => $source,
            'external_id' => $externalId,
            'time'        => $time instanceof \DateTimeInterface ? $time->format(\DateTimeInterface::ATOM) : $time,
            'text'        => trim($text),
        ];
        if ($thread !== null && $thread !== '') {
            $event['thread'] = $thread;
        }
        if ($author) {
            $event['author'] = array_filter($author, fn ($v) => $v !== null && $v !== '');
        }
        if ($refs) {
            $event['refs'] = array_values(array_unique($refs));
        }
        if ($attachments) {
            $event['attachments'] = array_values($attachments);
        }
        self::check($event);

        return $event;
    }

    /** Same rules as the server's schema (src/feed.ts FeedEvent). */
    public static function check(array $e): void
    {
        $bad = fn (string $why) => throw new \InvalidArgumentException("clbrain event: {$why}");
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/', (string) ($e['source'] ?? ''))) {
            $bad('source must be lowercase letters, numbers and dashes');
        }
        $id = (string) ($e['external_id'] ?? '');
        if ($id === '' || strlen($id) > 200 || preg_match('/\s/', $id)) {
            $bad('external_id must be 1-200 characters with no spaces');
        }
        if (!is_string($e['time'] ?? null) || strtotime($e['time']) === false) {
            $bad('time must be an ISO date-time');
        }
        $text = trim((string) ($e['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 20000) {
            $bad('text must be 1-20000 characters');
        }
        if (isset($e['thread']) && mb_strlen((string) $e['thread']) > 200) {
            $bad('thread is over 200 characters');
        }
        if (isset($e['author']['role']) && !in_array($e['author']['role'], self::ROLES, true)) {
            $bad('author role must be customer, staff or system');
        }
        if (count($e['refs'] ?? []) > 50) {
            $bad('at most 50 refs');
        }
        foreach ($e['refs'] ?? [] as $r) {
            if (!is_string($r) || strlen($r) > 300) {
                $bad('each ref is a string of at most 300 characters');
            }
        }
        if (count($e['attachments'] ?? []) > 20) {
            $bad('at most 20 attachments');
        }
    }
}
