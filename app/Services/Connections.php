<?php

namespace App\Services;

use App\Models\Application;
use App\Models\AppDomain;
use App\Models\Connection;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Connections (SPEC-platform §7): the schema of each type, validation, masking of secrets, and which sign-in
 * buttons a page shows. Google stays configured on the server (.env) and is not a row here.
 *
 *   oidc        any OpenID Connect provider (Google, Microsoft Entra, Okta, another Clauth) — platform or org
 *   apple       Sign in with Apple (OIDC, but its client secret is a JWT Clauth signs with the .p8 key, and it posts back)
 *   oauth       a plain OAuth 2 provider with a userinfo URL — platform or org
 *   meta        Facebook — platform only
 *   sms         SMS gateway for one-time codes (Semaphore, Twilio, Vonage) — platform only
 *   email-smtp  an organization's own email sender — org only
 */
class Connections
{
    public const TYPES = [
        'oidc' => 'Sign-in provider (Google, Microsoft, Okta, Apple, any OpenID Connect)',
        'apple' => 'Sign in with Apple',
        'oauth' => 'OAuth 2 provider',
        'meta' => 'Facebook',
        'sms' => 'SMS gateway',
        'email-smtp' => 'Email sender (SMTP)',
        'http' => 'Your own system (asked before each sign-in)',
        'authzen-pdp' => 'Outside policy engine (AuthZEN): also asked when apps check access',
    ];

    public const PLATFORM_ONLY = ['meta', 'sms'];

    /** Types added from another type's dialog instead of their own card (Apple: the sign-in provider dropdown). */
    public const NO_CARD = ['apple'];

    public const GUIDES = 'https://helloclauth.com/docs/sign-in-providers/';

    /**
     * Provider presets for the "Sign-in provider" dialog: what to prefill and which setup guide to open.
     * key => [label, type, name, issuer (placeholder when it needs your tenant/org), scopes, guide anchor]
     */
    public const PRESETS = [
        'google' => ['Google', 'oidc', 'Google', 'https://accounts.google.com', 'openid email profile', 'google'],
        'microsoft' => ['Microsoft (Entra ID / Microsoft 365)', 'oidc', 'Microsoft', 'https://login.microsoftonline.com/<tenant-id>/v2.0', 'openid email profile', 'microsoft'],
        'okta' => ['Okta', 'oidc', 'Okta', 'https://<your-org>.okta.com', 'openid email profile', 'okta'],
        'apple' => ['Apple', 'apple', 'Apple', null, null, 'apple'],
        'other' => ['Other OpenID Connect provider', 'oidc', '', '', 'openid email profile', 'other'],
    ];

    public const APPLE_ISSUER = 'https://appleid.apple.com';

    public const ORG_ONLY = ['email-smtp'];

    public const SMS_DRIVERS = ['semaphore' => 'Semaphore (Philippines)', 'twilio' => 'Twilio', 'vonage' => 'Vonage'];

    /** Fields per type: name => [label, rule, secret?] */
    public static function fields(string $type, bool $org): array
    {
        $signIn = [
            'show_button' => ['Show a button on the sign-in page', 'boolean'],
            'trust_email' => ['Link to an existing Clauth account with the same email', 'boolean'],
        ];
        $orgSignIn = $org ? [
            'domains' => ['Email domains of your people (one per line)', 'array'],
            'jit' => ['Create accounts for new people from these domains on first sign-in', 'boolean'],
            'require' => ['People with these email domains must sign in this way', 'boolean'],
        ] : [];

        return match ($type) {
            'oidc' => [
                'issuer' => ['Issuer URL', 'required|url|starts_with:https://'],
                'client_id' => ['Client ID', 'required|string|max:255'],
                'client_secret' => ['Client secret', 'required|string|max:500', true],
                'scopes' => ['Scopes', 'nullable|string|max:255'],
            ] + $signIn + $orgSignIn,
            'oauth' => [
                'authorize_url' => ['Authorize URL', 'required|url|starts_with:https://'],
                'token_url' => ['Token URL', 'required|url|starts_with:https://'],
                'userinfo_url' => ['User info URL', 'required|url|starts_with:https://'],
                'client_id' => ['Client ID', 'required|string|max:255'],
                'client_secret' => ['Client secret', 'required|string|max:500', true],
                'scopes' => ['Scopes', 'nullable|string|max:255'],
                'id_field' => ['User id field', 'nullable|string|max:60'],
                'email_field' => ['Email field', 'nullable|string|max:60'],
                'name_field' => ['Name field', 'nullable|string|max:60'],
            ] + $signIn + $orgSignIn,
            'apple' => [
                'client_id' => ['Services ID (client ID), e.g. com.example.signin', 'required|string|max:255'],
                'team_id' => ['Team ID', 'required|string|alpha_num|size:10'],
                'key_id' => ['Key ID', 'required|string|alpha_num|size:10'],
                'private_key' => ['Private key (.p8 file contents)', 'required|string|max:2000|starts_with:-----BEGIN PRIVATE KEY-----', true],
            ] + $signIn + $orgSignIn,
            'meta' => [
                'client_id' => ['App ID', 'required|string|max:100'],
                'client_secret' => ['App secret', 'required|string|max:200', true],
                'show_button' => ['Show a button on the sign-in page', 'boolean'],
            ],
            'sms' => [
                'driver' => ['Provider', 'required|in:'.implode(',', array_keys(self::SMS_DRIVERS))],
                'api_key' => ['API key / Account SID', 'required|string|max:255', true],
                'api_secret' => ['API secret / Auth token (Twilio, Vonage)', 'nullable|string|max:255', true],
                'sender' => ['Sender name or number', 'nullable|string|max:20'],
            ],
            'http' => [
                'url' => ['URL Clauth posts to (HTTPS)', 'required|url|starts_with:https://'],
                'secret' => ['Signing secret (HMAC-SHA256 of the body, header X-Clauth-Signature)', 'required|string|min:16|max:255', true],
            ],
            'authzen-pdp' => [
                'url' => ['Evaluation URL (POST, AuthZEN 1.0)', 'required|url|starts_with:https://'],
                'token' => ['Bearer token it expects', 'nullable|string|max:500', true],
                'apps' => ['Only for these app keys (one per line; empty = every app)', 'array'],
            ],
            'email-smtp' => [
                'host' => ['SMTP host', 'required|string|max:190'],
                'port' => ['Port', 'required|integer|between:1,65535'],
                'encryption' => ['Encryption', 'nullable|in:tls,ssl'],
                'username' => ['Username', 'nullable|string|max:190'],
                'password' => ['Password', 'nullable|string|max:255', true],
                'from_address' => ['From address', 'required|email'],
                'from_name' => ['From name', 'nullable|string|max:80'],
            ],
            default => [],
        };
    }

    public static function secretFields(string $type): array
    {
        return array_keys(array_filter(self::fields($type, true), fn ($f) => $f[2] ?? false));
    }

    /**
     * Validate $input for a new or changed connection and return the config to store. Secrets left empty on an
     * update keep their old value (they are write-only).
     */
    public static function config(string $type, bool $org, array $input, ?Connection $existing = null): array
    {
        $fields = self::fields($type, $org);
        $old = $existing?->config ?? [];
        $data = [];
        $rules = [];
        foreach ($fields as $name => [$label, $rule]) {
            $secret = $fields[$name][2] ?? false;
            $v = $input[$name] ?? null;
            if (in_array($name, ['domains', 'apps'], true) && is_string($v)) {
                $v = collect(preg_split('/[\s,]+/', $v))->map(fn ($d) => strtolower(trim($d, " @.\t")))->filter()->unique()->values()->all();
            }
            if ($secret && ($v === null || $v === '') && isset($old[$name])) {
                $v = $old[$name];
            }
            if (str_contains($rule, 'boolean')) {
                $v = filter_var($v ?? ($old[$name] ?? false), FILTER_VALIDATE_BOOLEAN);
            }
            $data[$name] = $v;
            $rules[$name] = $rule;
        }
        $rules['domains.*'] = 'string|max:190|regex:/^([a-z0-9-]+\.)+[a-z]{2,}$/';
        $rules['apps.*'] = 'string|max:60';
        $v = validator($data, $rules, [], collect($fields)->map(fn ($f) => $f[0])->all());
        $v->validate();
        if ($org && in_array($type, ['oidc', 'oauth', 'apple'], true) && empty($data['domains'])) {
            throw ValidationException::withMessages(['domains' => 'List the email domains of your people (e.g. acme.com).']);
        }

        return array_filter($data, fn ($x) => $x !== null && $x !== '');
    }

    /** Config with secrets replaced by "set". */
    public static function masked(Connection $c): array
    {
        $cfg = $c->config ?? [];
        foreach (self::secretFields($c->type) as $s) {
            if (isset($cfg[$s])) {
                $cfg[$s] = '••••••';
            }
        }

        return $cfg;
    }

    public static function newKey(string $name, ?Organization $org): string
    {
        $base = Str::limit(Str::slug(($org ? $org->slug.'-' : '').$name) ?: 'connection', 32, '');
        $key = $base;
        for ($i = 2; Connection::where('key', $key)->exists() || in_array($key, ['google', 'code', 'locked', '2fa'], true); $i++) {
            $key = "$base-$i";
        }

        return $key;
    }

    /** Signing in through this provider needs no 2-step code: Google and the platform's own Facebook, when the setting is on. */
    public static function skipsTwoStep(string $provider, ?Connection $c): bool
    {
        return Settings::get('provider_skips_two_step') && ($c ? $c->type === 'meta' && ! $c->organization_id : $provider === 'google');
    }

    /** Sign-in buttons for this page: platform ones, plus the connections of organizations the app or domain belongs to. */
    public static function buttons(?Application $app, ?AppDomain $domain)
    {
        $orgIds = collect();
        if ($app) {
            $orgIds = $orgIds->merge($app->organizations()->pluck('organizations.id'));
        }
        if ($domain?->organization_id) {
            $orgIds->push($domain->organization_id);
        }

        return Connection::whereIn('type', \App\Models\Connection::SIGN_IN_TYPES)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('organization_id')->orWhereIn('organization_id', $orgIds->unique()->all()))
            ->orderByRaw('organization_id is null')->orderBy('name')->get()
            ->filter(fn (Connection $c) => $c->cfg('show_button', true));
    }

    /** An organization connection that people with this email must use (home-realm discovery), or null. */
    public static function required(string $email): ?Connection
    {
        $domain = strtolower(Str::after($email, '@'));

        return Connection::whereIn('type', ['oidc', 'oauth', 'apple'])->where('status', 'active')->whereNotNull('organization_id')->get()
            ->first(fn (Connection $c) => $c->cfg('require') && in_array($domain, $c->cfg('domains', []), true));
    }

    public static function sms(): ?Connection
    {
        return Connection::where('type', 'sms')->whereNull('organization_id')->where('status', 'active')->first();
    }

    public static function mailerFor(?Organization $org): ?Connection
    {
        return $org ? Connection::where('type', 'email-smtp')->where('organization_id', $org->id)->where('status', 'active')->first() : null;
    }

    /** Validation for the API/console "type" field given who owns it. */
    public static function typeRule(bool $org): array
    {
        return ['required', Rule::in(array_keys(array_diff_key(self::TYPES, array_flip($org ? self::PLATFORM_ONLY : self::ORG_ONLY))))];
    }

    public static function json(Connection $c): array
    {
        return ['key' => $c->key, 'type' => $c->type, 'name' => $c->name, 'org' => $c->organization?->slug, 'status' => $c->status,
            'config' => self::masked($c), 'callback_url' => $c->isSignIn() ? Domains::mainUrl("login/c/{$c->key}/callback") : null,
            'last_used_at' => $c->last_used_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String()];
    }

    /**
     * A Google or Facebook account is only ever linked to the Clauth account with the same email. Google always gives
     * one; Facebook may not (then there's nothing to compare). Other providers aren't held to this: work accounts and
     * Apple's private addresses differ on purpose. Links made before this rule keep working.
     */
    public static function emailMismatch(string $provider, ?Connection $c, ?string $providerEmail, string $accountEmail): bool
    {
        $providerEmail = mb_strtolower(trim((string) $providerEmail));
        $same = $providerEmail === mb_strtolower(trim($accountEmail));

        return match (true) {
            ! $c && $provider === 'google' => ! $same,
            $c?->type === 'meta' => $providerEmail !== '' && ! $same,
            default => false,
        };
    }

    /** May a person signed in through $c be linked to $user by email? (SPEC-platform §7, takeover rules) */
    public static function mayLinkByEmail(Connection $c, User $user, bool $emailVerified): bool
    {
        if ($c->organization_id) {
            // An organization's provider only vouches for people who belong to that organization alone — it must not
            // be able to take over someone who also works for another organization.
            $orgs = $user->organizations()->pluck('organizations.id');

            return $orgs->count() === 1 && $orgs->first() === $c->organization_id && ! $user->isOwner()
                && in_array(strtolower(Str::after($user->email, '@')), $c->cfg('domains', []), true);
        }

        return self::vouchesForEmail($c, $emailVerified);
    }

    /** Is a platform provider's word enough that this email is the person's? (Facebook's never is: it doesn't say.) */
    public static function vouchesForEmail(Connection $c, bool $emailVerified): bool
    {
        return $c->cfg('trust_email', in_array($c->type, ['oidc', 'apple'], true)) && $emailVerified;
    }
}
