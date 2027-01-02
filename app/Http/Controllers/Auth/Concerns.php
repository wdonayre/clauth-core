<?php

namespace App\Http\Controllers\Auth;

use App\Mail\NewDeviceMail;
use App\Models\Application;
use App\Models\OAuthClient;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Domains;
use App\Services\PendingTwoStep;
use App\Services\Settings;
use App\Services\Sso;
use App\Services\Theme;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Shared sign-in helpers: which app is this flow for, pending user, finishing the sign-in. */
trait Concerns
{
    protected function flowApp(Request $request): ?Application
    {
        $domain = $request->attributes->get('clauth.domain');
        $app = null;
        if ($id = $request->session()->get('login.client_id')) {
            $app = OAuthClient::with('app')->find($id)?->app;
        } elseif ($key = $request->session()->get('login.app_key')) {
            $app = Application::where('key', $key)->first();
        }
        if ($domain) {
            // On a custom domain only its own apps are named; with one app, everything is that app's.
            return $domain->serves($app) ? $app : ($domain->apps->count() === 1 ? $domain->apps->first() : null);
        }

        return $app;
    }

    /** The page's look: the flow's app, else (on a shared custom domain) the domain's brand app. */
    protected function theme(Request $request): array
    {
        $domain = $request->attributes->get('clauth.domain');
        $app = $this->flowApp($request) ?? $domain?->brandApp();
        // A designed theme on the domain applies when the app has none of its own (SPEC-platform §8.4).
        $designed = ! $app?->signin_theme_id && $domain?->signin_theme_id ? \App\Models\SigninTheme::find($domain->signin_theme_id) : null;
        $theme = Theme::for($app, $designed);
        $theme['brand'] = $request->attributes->get('clauth.domain')?->brandName();

        return $theme;
    }

    /** Which "Continue with …" buttons a sign-in page shows for this app: one rule set for login, invite and the rest. */
    protected function providerButtons(Request $request, ?Application $app): array
    {
        $rules = \App\Services\SigninPolicies::rules($app);

        return ['google' => SocialController::enabled('google') && $rules['google'],
            'connections' => \App\Services\Connections::buttons($app, $request->attributes->get('clauth.domain'))
                ->filter(fn ($c) => \App\Services\SigninPolicies::allowsVia($app, $c->key))->values()];
    }

    /** Which self sign-up applies here: 'app' (the app's own, when it's open), 'account' (a Clauth account) or null. */
    protected function signupMode(?Application $app): ?string
    {
        if ($app && $app->publisher && ! $app->isSuspended() && \App\Services\SigninPolicies::rules($app)['registration'] === 'open') {
            return 'app';
        }

        return Settings::get('account_signup') ? 'account' : null;
    }

    /** Send a locked-out person to the "Too many tries" page, which counts down their real time left. */
    protected function toLocked(Request $request, User $user)
    {
        $request->session()->put('login.locked_until', $user->locked_until?->getTimestamp());

        return redirect()->route('login.locked');
    }

    /** The user who passed the password step but not yet 2-step (or a signed-in user stepping up). */
    protected function pendingUser(Request $request): ?User
    {
        $id = $request->session()->get('login.user_id');

        return $id ? User::find($id) : $request->user();
    }

    protected function deviceToken(Request $request): ?string
    {
        return $request->cookie('clauth_dev');
    }

    protected function deviceRow(Request $request, User $user): ?UserDevice
    {
        $t = $this->deviceToken($request);

        return $t ? UserDevice::where('user_id', $user->id)->where('cookie_hash', hash('sha256', $t))->first() : null;
    }

    protected function isTrustedDevice(Request $request, User $user): bool
    {
        $d = $this->deviceRow($request, $user);

        return $d && $d->trusted_until && $d->trusted_until->isFuture() && ! $user->isAdmin();
    }

    /** The password was right (and changed if it had to be): 2-step if needed, else finish signing in. */
    protected function afterPassword(Request $request, User $user)
    {
        $app = $this->flowApp($request);
        if (\App\Services\Claims::mfaRequired($user, $app)) {
            if (! $user->hasSecondFactor()) {
                return redirect()->route('login.mfa.setup');
            }
            if ($this->isTrustedDevice($request, $user)) {
                return $this->completeLogin($request, $user, ['pwd'], true);
            }
            PendingTwoStep::start($request, $user);

            return redirect()->route('login.mfa');
        }

        return $this->completeLogin($request, $user, ['pwd'], false);
    }

    /** They proved a provider account was theirs, then signed in their usual way: link it now (ProviderSignupController::existing). */
    private function linkWaitingProvider(Request $request, User $user): void
    {
        $w = $request->session()->pull(ProviderSignupController::LINK_AFTER);
        if (! $w || $w['user_id'] !== $user->id || time() - $w['at'] > 1800
            || ! (SocialController::enabled($w['provider']) || \App\Models\Connection::where('key', $w['provider'])->where('status', 'active')->exists())
            || \App\Models\SocialIdentity::where('provider', $w['provider'])->where('provider_id', $w['id'])->exists()
            || \App\Services\Connections::emailMismatch($w['provider'], \App\Models\Connection::where('key', $w['provider'])->first(), $w['email'], $user->email)) {
            return;
        }
        $user->socialIdentities()->updateOrCreate(['provider' => $w['provider']], ['provider_id' => $w['id'], 'email' => $w['email']]);
        \App\Services\Audit::log('security.social_linked', 'security', $user, after: ['provider' => $w['provider'], 'email' => $w['email'], 'via' => 'sign-in'], actorId: $user->id, actorType: 'user');
        $request->session()->flash('status', "{$w['label']} linked. You can now use “Continue with {$w['label']}”.");
    }

    /** Sign the user in for real. $mfa = second factor verified (or trusted device). */
    protected function completeLogin(Request $request, User $user, array $amr, bool $mfa, bool $trustDevice = false)
    {
        if ($user->must_change_password) {
            // Whatever way they got here (2-step page, a sign-in button), a temporary password is replaced first.
            $request->session()->put('login.user_id', $user->id);

            return redirect()->route('login.new-password');
        }
        $remember = (bool) $request->session()->pull('login.remember', false);
        $intended = $request->session()->get('url.intended');
        $clientId = $request->session()->get('login.client_id');
        $appKey = $request->session()->get('login.app_key');

        Auth::login($user, $remember);
        $request->session()->regenerate();
        $request->session()->forget(['login.user_id', 'login.mfa_attempts', 'login.mfa_secret', 'login.recovery_codes', 'login.amr', 'login.locked_until', PendingTwoStep::KEY]);
        $via = $request->session()->pull('login.via') ?? (in_array('pwd', $amr, true) ? 'password' : null);
        $request->session()->put(['auth.amr' => $amr, 'auth.time' => time(), 'auth.mfa' => $mfa, 'auth.via' => $via]);
        if ($clientId) {
            $request->session()->put('login.client_id', $clientId);
        }
        if ($appKey) {
            $request->session()->put('login.app_key', $appKey);
        }
        if ($intended) {
            $request->session()->put('url.intended', $intended);
        }
        $user->forceFill(['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now()])->save();

        $this->linkWaitingProvider($request, $user);

        // Device bookkeeping: new-device email + optional "trust this device".
        $token = $this->deviceToken($request);
        $device = $token ? $this->deviceRow($request, $user) : null;
        if (! $device) {
            $token = Str::random(40);
            $isFirst = ! $user->devices()->exists();
            $device = $user->devices()->create(['cookie_hash' => hash('sha256', $token)]);
            if (! $isFirst && Settings::get('new_device_email')) {
                rescue(fn () => Mail::to($user->email)->send(\App\Services\Templates::mail('new_device', null, ['name' => $user->name, 'device' => (string) $request->userAgent(), 'ip' => (string) $request->ip()], $user->locale) ?? new NewDeviceMail($user, (string) $request->userAgent(), (string) $request->ip())), report: true);
            }
        }
        $device->forceFill([
            'user_agent' => substr((string) $request->userAgent(), 0, 500), 'ip' => $request->ip(), 'last_seen_at' => now(),
            'trusted_until' => $trustDevice ? now()->addDays((int) Settings::get('trusted_device_days')) : $device->trusted_until,
        ])->save();
        Cookie::queue(Cookie::make('clauth_dev', $token, 60 * 24 * 400, null, null, null, true, false, 'lax'));
        Sso::register($request, $user);

        // Signed in on an app's own domain: sign this browser in on the main domain too (one hop), so every
        // other app — whatever its sign-in domain — recognises the person.
        // (Untrusted domains — another organization's — stay on their own: their session doesn't spread to main.)
        if ($request->attributes->get('clauth.domain')?->isTrusted()) {
            $return = $request->session()->pull('url.intended') ?: Domains::mainUrl('account');
            $ticket = Sso::issue(Sso::snapshot($request, $user) + ['to' => 'main', 'return' => $return]);

            return redirect()->away(Domains::mainUrl('sso/adopt?ticket='.$ticket));
        }

        return redirect()->intended(route('account'));
    }
}
