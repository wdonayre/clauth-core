<?php

namespace App\Services;

use App\Models\AppRole;
use App\Models\Application;
use App\Models\Grant;
use App\Models\Organization;
use App\Models\User;
use CLBrain\Laravel\Brain;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tells an organization's CLBrain brain about business changes in Clauth: people joining or leaving, their role in
 * the organization and in each app, the organization being created or archived, apps connected to it (config/clbrain.php).
 *
 * One brain per organization: CLBRAIN_ORGS maps a Clauth organization id to its brain slug; anything else writes
 * nothing. Each event is a row in `clbrain_outbox` (with its `brain`), written on the app's connection, so it commits
 * or rolls back with the change; `php artisan clbrain:orgs send` (every minute) posts each brain's rows with its own
 * URL and secret. Never throws, never blocks on the brain, never carries passwords, tokens, codes, sign-ins or IPs.
 */
class BrainFeed
{
    /** @var array<string, Brain> */
    private static array $brains = [];

    /** @var (callable(string,array,string):array{0:int,1:string})|null */
    private static $transport = null;

    /**
     * Clauth's settings with what the CLBrain Platform tab sent (0.3.0 setup call, table clbrain_settings) laid over
     * them: resolving the package's Brain once applies them to config('clbrain'). A setup call for one brain comes back
     * in the package's one-brain shape (url = that brain's events URL, secret, accounts = organization slugs), for
     * several brains in its several-brains shape (url = server, brains.<slug>.secret, orgs.<slug> = brain).
     */
    private static function settings(): array
    {
        if (! self::$applied) {
            self::$applied = true;
            rescue(fn () => app(Brain::class), report: false);
        }

        return (array) config('clbrain', []);
    }

    private static bool $applied = false;

    /** @var array<string, ?string> organization id => slug */
    private static array $slugs = [];

    /** The events URL with {brain}: CLBRAIN_URL, else the brain server a setup call gave. '' = off. */
    private static function template(): string
    {
        $c = self::settings();
        $t = trim((string) ($c['url_template'] ?? ''));
        if ($t !== '') {
            return $t;
        }
        $u = rtrim(trim((string) ($c['url'] ?? '')), '/');

        // One brain's events URL (one-brain shape) becomes the {brain} template; a plain server address stays as it is.
        return (string) preg_replace('#/v1/orgs/[a-z0-9-]+/events$#', '/v1/orgs/{brain}/events', $u);
    }

    /** Organization id or slug => brain slug, from CLBRAIN_ORGS and from a setup call. */
    private static function map(): array
    {
        $c = self::settings();
        $map = (array) ($c['orgs'] ?? []);
        $one = $c['setup_brains'][0] ?? null;
        if ($one && empty($c['brains'])) {
            foreach ((array) ($c['accounts'] ?? []) as $acct) {
                $map[(string) $acct] ??= $one;
            }
        }

        return $map;
    }

    public static function on(): bool
    {
        return self::template() !== '';
    }

    /** The brain slug of a Clauth organization (mapped by its id or its slug), or null when unmapped (or off). */
    public static function brainFor(?string $orgId): ?string
    {
        if (! self::on() || ! $orgId) {
            return null;
        }
        $map = self::map();
        if (isset($map[$orgId])) {
            return $map[$orgId];
        }
        if (! array_key_exists($orgId, self::$slugs)) {
            self::$slugs[$orgId] = Organization::withTrashed()->whereKey($orgId)->value('slug');
        }

        return self::$slugs[$orgId] !== null ? ($map[self::$slugs[$orgId]] ?? null) : null;
    }

    /** @return list<string> */
    public static function brains(): array
    {
        return self::on() ? array_values(array_unique(array_values(self::map()))) : [];
    }

    public static function url(string $brain): string
    {
        $t = self::template();

        return str_contains($t, '{brain}') ? str_replace('{brain}', $brain, $t) : rtrim($t, '/').'/v1/orgs/'.$brain.'/events';
    }

    public static function secret(string $brain): string
    {
        $c = self::settings();
        $s = (string) ($c['secrets'][$brain] ?? '');
        $s = $s !== '' ? $s : (string) ($c['brains'][$brain]['secret'] ?? '');
        if ($s === '' && ($c['setup_brains'][0] ?? null) === $brain && empty($c['brains'])) {
            $s = (string) ($c['secret'] ?? '');
        }

        return $s;
    }

    /** The organizations for the Platform tab's picker (0.3.0 GET /clbrain/accounts): id = slug, with its brain. */
    public static function accounts(): array
    {
        return Organization::orderBy('name')->get(['id', 'slug', 'name'])
            ->map(fn (Organization $o) => ['id' => $o->slug, 'name' => $o->name, 'brain' => self::brainFor($o->id)])->all();
    }

    /** The package's Brain for one brain slug: its URL, secret and rows. */
    public static function brain(string $brain): Brain
    {
        if (! isset(self::$brains[$brain])) {
            self::$brains[$brain] = new Brain(app('db'), array_merge((array) config('clbrain', []), [
                'url' => self::url($brain), 'secret' => self::secret($brain), 'brain' => $brain,
            ]));
            self::$brains[$brain]->useTransport(self::$transport);
        }

        return self::$brains[$brain];
    }

    /** Tests: replace the HTTP call for every brain (null = the real one); also forgets built brains. */
    public static function useTransport(?callable $transport): void
    {
        self::$transport = $transport;
        self::forget();
    }

    public static function forget(): void
    {
        self::$brains = [];
        self::$slugs = [];
        self::$applied = false;
    }

    /** Queue one event for $orgId's brain. False when skipped (off, unmapped, type not listed) or not written. */
    public static function record(?string $orgId, string $type, string $what, string $text, array $refs = [], ?string $thread = null): bool
    {
        $brain = self::brainFor($orgId);
        if (! $brain) {
            return false;
        }
        try {
            return self::brain($brain)->record($type, 'org/'.$orgId.'/'.$what.'/'.Str::lower((string) Str::ulid()), $text,
                now(), $thread ?? self::orgRef($orgId), self::actor(), array_values(array_unique(array_merge($refs, [self::orgRef($orgId)]))));
        } catch (\Throwable $e) {
            Log::warning('clbrain: '.$type.' not queued: '.$e->getMessage());

            return false;
        }
    }

    // ---- What Clauth calls -------------------------------------------------------------------------------------

    /** A person's app role in an organization was given, changed or removed (Grant observer). */
    public static function grant(Grant $g, string $change, ?int $oldRoleId = null): void
    {
        if (! self::brainFor($g->organization_id)) {
            return;
        }
        $user = User::withTrashed()->find($g->user_id);
        $app = Application::withTrashed()->find($g->app_id);
        $org = Organization::withTrashed()->find($g->organization_id);
        if (! $user || ! $app || ! $org) {
            return;
        }
        $role = self::roleName($g->app_role_id);
        $old = $oldRoleId ? self::roleName($oldRoleId) : null;
        $who = $user->name;
        $by = self::by();
        $text = match ($change) {
            'granted' => $by ? "{$by} gave {$who} the {$role} role in {$app->name} at {$org->name}." : "{$who} got the {$role} role in {$app->name} at {$org->name}.",
            'changed' => ($by ? "{$by} changed {$who}'s role" : "{$who}'s role changed")." in {$app->name} at {$org->name} from {$old} to {$role}.",
            default => ($by ? "{$by} removed {$who}'s access" : "{$who} lost access")." to {$app->name} at {$org->name} (was {$old}).",
        };
        self::record($org->id, 'access.'.$change, 'access/'.$user->id.'/'.$app->id, $text,
            [self::userRef($user), self::appRef($app)], self::userRef($user));
    }

    /** Someone joined an organization, left it, or their role in it changed (organization_user pivot). */
    public static function member(string $orgId, string $userId, string $change, ?string $role = null, ?string $oldRole = null): void
    {
        if (! self::brainFor($orgId)) {
            return;
        }
        $user = User::withTrashed()->find($userId);
        $org = Organization::withTrashed()->find($orgId);
        if (! $user || ! $org) {
            return;
        }
        $who = $user->name;
        $by = self::by($user);
        $label = fn (?string $r) => strtolower(Organization::ROLES[$r ?? 'member'] ?? (string) $r);
        [$type, $text] = match ($change) {
            'joined' => ['person.joined', $by ? "{$by} added {$who} to {$org->name} as {$label($role)}." : "{$who} joined {$org->name} as {$label($role)}."],
            'role' => ['person.org_role_changed', ($by ? "{$by} changed {$who}'s role" : "{$who}'s role changed")." in {$org->name} from {$label($oldRole)} to {$label($role)}."],
            default => ['person.left', $by ? "{$by} removed {$who} from {$org->name}." : "{$who} left {$org->name}."],
        };
        self::record($org->id, $type, 'member/'.$user->id, $text, [self::userRef($user)], self::userRef($user));
    }

    /** The organization was created, moved to the archive, or restored. */
    public static function org(Organization $org, string $change): void
    {
        $by = self::by();
        $text = match ($change) {
            'created' => ($by ? "{$by} created" : 'Created')." the organization {$org->name} in Clauth.",
            'archived' => ($by ? "{$by} moved" : 'Moved')." {$org->name} to the archive in Clauth: its apps stop signing people in until it is restored.",
            default => ($by ? "{$by} restored" : 'Restored')." {$org->name} from the archive in Clauth.",
        };
        self::record($org->id, 'org.'.$change, 'org', $text);
    }

    /** An app was connected to (or disconnected from) the organization: its people can (no longer) be given access. */
    public static function app(Application $app, Organization $org, bool $connected): void
    {
        $by = self::by();
        $text = $connected
            ? ($by ? "{$by} connected" : 'Connected')." {$app->name} to {$org->name}: its people can now be given access to it."
            : ($by ? "{$by} disconnected" : 'Disconnected')." {$app->name} from {$org->name}: nobody there can sign in to it now.";
        self::record($org->id, $connected ? 'app.connected' : 'app.disconnected', 'app/'.$app->id, $text, [self::appRef($app)], self::appRef($app));
    }

    // ---- Refs and people ------------------------------------------------------------------------------------------

    /** Same form as Brain::staff() gives other apps for a Clauth user: clauth:user/<sub>. */
    public static function userRef(User $u): string
    {
        return 'clauth:user/'.$u->sub();
    }

    public static function orgRef(string $orgId): string
    {
        return 'clauth:org/'.$orgId;
    }

    public static function appRef(Application $a): string
    {
        return 'clauth:app/'.$a->id;
    }

    /** Who made the change: the signed-in person (name + clauth:user/<sub> only), or Clauth itself. */
    private static function actor(): array
    {
        $u = auth()->user();

        return $u instanceof User
            ? ['name' => (string) $u->name, 'role' => 'staff', 'id' => self::userRef($u)]
            : ['name' => 'Clauth', 'role' => 'system'];
    }

    /** The actor's name for the sentence, unless the person did it themselves (or nobody is signed in). */
    private static function by(?User $subject = null): ?string
    {
        $u = auth()->user();

        return $u instanceof User && (! $subject || $u->id !== $subject->id) ? (string) $u->name : null;
    }

    private static function roleName(?int $id): string
    {
        $r = $id ? AppRole::find($id) : null;

        return $r ? ($r->name ?: $r->key) : 'unknown';
    }
}
