<?php
declare(strict_types=1);

namespace CLBrain\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool record(string $type, string $externalId, string $text, \DateTimeInterface|string|null $time = null, ?string $thread = null, ?array $author = null, array $refs = [], array $attachments = [])
 * @method static bool queue(array $event)
 * @method static string ref(string $type, string|int $id)
 * @method static ?string url(string $ref)
 * @method static ?array staff(?object $user, string $nameField = 'name', string $clauthField = 'clauth_sub')
 * @method static bool configured()
 * @method static bool enabled()
 * @method static bool wants(string $type)
 * @method static \CLBrain\Outbox outbox()
 * @method static ?array about(string $ref, int $limit = 50)
 * @method static ?array page(string $name, int $limit = 20)
 * @method static ?array timeline(array $q = [])
 * @method static ?array digest(?string $date = null, int $limit = 100)
 * @method static ?array recall(string $query, int $limit = 10)
 * @method static ?array ask(string $question)
 * @method static string readError()
 *
 * @see \CLBrain\Laravel\Brain
 */
final class Brain extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \CLBrain\Laravel\Brain::class;
    }
}
