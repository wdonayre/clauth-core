<?php

namespace App\Http\Controllers\Auth;

use App\Models\AccessProfile;
use App\Models\Application;
use App\Models\Connection;
use App\Models\User;
use App\Services\Access;
use App\Services\Audit;
use App\Services\Claims;
use App\Services\Connections;
use App\Services\Limits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** What self sign-up does the same way with a password or a provider: who may, what they get, and the first sign-in. Needs Concerns. */
trait CreatesAccounts
{
    /** Why this address can't sign up here, or null. $mode: 'app' | 'account'. */
    protected function signupRefused(?Application $app, ?array $rules, string $mode, string $email): ?string
    {
        if ($mode !== 'app') {
            return null;
        }
        if ($rules['open_domains'] && ! in_array(Str::after($email, '@'), $rules['open_domains'], true)) {
            return 'Sign-up is only open to addresses at '.implode(', ', $rules['open_domains']).'.';
        }

        return Limits::exceeded($app->publisher, 'people');
    }

    /** At most 20 sign-ups per email domain per hour (on top of the per-IP throttle on the routes). Counts this one. */
    protected function tooManyFromDomain(string $email): ?string
    {
        $key = 'signup-domain:'.Str::after($email, '@');
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return 'Too many new accounts for this email domain right now. Try again in an hour.';
        }
        RateLimiter::hit($key, 3600);

        return null;
    }

    /**
     * The account, and in 'app' mode its place in the app's organization with the sign-up access profile. The caller has
     * proved the email. $identity: the provider account to link ([provider, provider_id, email]), or [].
     */
    protected function createAccount(?Application $app, ?array $rules, string $mode, array $attrs, array $identity): User
    {
        return DB::transaction(function () use ($app, $rules, $mode, $attrs, $identity) {
            $user = User::create($attrs + ['status' => 'active', 'email_verified_at' => now()]);
            if ($identity) {
                $user->socialIdentities()->create($identity + ['last_used_at' => now()]);
            }
            $via = $identity ? ['via' => $identity['provider']] : [];
            if ($mode === 'account') {
                Audit::log('user.signed_up', 'admin', $user, after: ['app' => $app?->key, 'account_only' => true] + $via, appId: $app?->id, actorId: $user->id, actorType: 'user');

                return $user;
            }
            $org = $app->publisher;
            $user->organizations()->attach($org->id, ['joined_at' => now(), 'role' => 'member']);
            if ($rules['open_profile'] && ($profile = AccessProfile::where('organization_id', $org->id)->where('key', $rules['open_profile'])->first())) {
                $user->accessProfiles()->attach($profile->id, ['assigned_by' => null, 'assigned_at' => now()]);
            }
            Access::resolve($user, $org, 'signed up to '.$app->key, null);
            Audit::log('user.signed_up', 'admin', $user, after: ['app' => $app->key, 'profile' => $rules['open_profile']] + $via, appId: $app->id, orgId: $org->id, actorId: $user->id, actorType: 'user');

            return $user;
        });
    }

    /** First sign-in of a new account. $back: the app's own sign-in domain it started on (return there through SSO). */
    protected function enter(Request $request, User $user, ?Application $app, string $mode, array $amr, ?string $back)
    {
        $request->session()->regenerate();
        $request->session()->put(['login.user_id' => $user->id, 'login.amr' => $amr]);
        if ($back) {
            $request->session()->put('url.intended', "https://$back/login?sso=1");
        } elseif ($mode === 'account' && ! $app && ! $request->session()->has('url.intended')) {
            $request->session()->put('url.intended', route('welcome'));
        }
        $via = (string) $request->session()->get('login.via');
        $skip = $amr === ['fed'] && Connections::skipsTwoStep($via, Connection::where('key', $via)->first());
        if ($mode === 'app' && ! $skip && Claims::mfaRequired($user, $app)) {
            return redirect()->route('login.mfa.setup');
        }

        return $this->completeLogin($request, $user->fresh(), $amr, $skip);
    }
}
