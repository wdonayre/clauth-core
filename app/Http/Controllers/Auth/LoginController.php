<?php

namespace App\Http\Controllers\Auth;

use App\Mail\LockoutMail;
use App\Models\User;
use App\Services\Audit;
use App\Services\Claims;
use App\Services\Connections;
use App\Services\Domains;
use App\Services\Settings;
use App\Services\SigninPolicies;
use App\Services\Sso;
use App\Services\Templates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class LoginController
{
    use Concerns;

    public function show(Request $request)
    {
        if ($request->user() && ! $request->session()->has('login.client_id')) {
            return redirect()->route('account');
        }

        // On an app's own domain: first ask the main domain whether this browser is already signed in.
        $domain = $request->attributes->get('clauth.domain');
        if ($domain && $request->query('sso')) {
            // Back from "Continue with Google" on the main domain: ask main again so the new sign-in is picked up.
            $request->session()->forget(['sso.checked', 'login.prompted']);
        }
        if ($domain && ! $request->user() && ! $request->session()->get('sso.checked') && ! $request->session()->get('login.prompted')) {
            $state = Str::random(40);
            $request->session()->put(['sso.state' => $state, 'sso.return' => $request->session()->get('url.intended') ?: '/login']);

            return redirect()->away(Domains::mainUrl('sso/check?'.http_build_query(['host' => $domain->host, 'state' => $state])));
        }

        $socialError = SocialController::errors()[(string) $request->query('social_error')] ?? null;

        $app = $this->flowApp($request);
        $rules = SigninPolicies::rules($app);

        return view('auth.login', ['theme' => $this->theme($request), 'app' => $app, 'socialError' => $socialError]
            + $this->providerButtons($request, $app) + [
                // Not when the app asked for a fresh sign-in: a session already open at Clauth would answer for it.
                'clauthButton' => $domain?->clauthButton() && ! $request->session()->get('login.prompted'),
                'codeSignIn' => LoginCodeController::available($app), 'passwordForm' => $rules['password'],
                'signup' => ($app && $rules['registration'] === 'open') || Settings::get('account_signup'), 'policyNotice' => $request->session()->pull('login.policy_notice')]);
    }

    /**
     * "Continue with Clauth" on an address that carries its app's own brand: over to Clauth's own sign-in page on the
     * main domain, then back signed in through the usual SSO check (/login?sso=1). Someone already signed in there
     * comes straight back.
     */
    public function viaClauth(Request $request)
    {
        if ($domain = $request->attributes->get('clauth.domain')) {
            abort_unless($domain->clauthButton(), 404);
            if ($request->session()->get('login.prompted')) {
                return redirect()->route('login');
            }

            return redirect()->away(Domains::mainUrl('login/clauth?'.http_build_query(['back' => $domain->host])));
        }
        // Main domain. Only an address that shows the button may be returned to (no open redirect).
        $back = Domains::activeFor(strtolower((string) $request->query('back')));
        abort_unless($back?->clauthButton(), 404);
        $return = "https://{$back->host}/login?sso=1";
        if ($request->user()) {
            return redirect()->away($return);
        }
        // Clauth's own page, not the look of an app this browser was signing in to before.
        $request->session()->forget(['login.client_id', 'login.app_key']);
        $request->session()->put('url.intended', $return);

        return redirect()->route('login');
    }

    public function store(Request $request)
    {
        // People whose organization requires its own sign-in (e.g. Microsoft 365) go there, whatever they typed.
        if ($request->filled('email') && filter_var($request->input('email'), FILTER_VALIDATE_EMAIL) && ($c = Connections::required((string) $request->input('email')))) {
            return redirect()->route('login.connection', ['key' => $c->key, 'login_hint' => mb_strtolower(trim($request->input('email'))), 'remember' => $request->boolean('remember') ? 1 : null]);
        }
        if (! SigninPolicies::rules($this->flowApp($request))['password']) {
            return back()->withErrors(['email' => 'This app doesn’t use passwords. Use one of the buttons above.']);
        }
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
        $fail = fn (string $msg) => back()->withInput($request->only('email', 'remember'))->withErrors(['email' => $msg]);

        if (! $user || ! $user->password) {
            if ($user && $user->status === 'invited') {
                return $fail('Your account isn’t set up yet. Use the link in your invite email.');
            }
            Hash::check($data['password'], '$2y$12$abcdefghijklmnopqrstuuJ5a0rLBZT6Ql5rjZaEuk3E0Zy8lKcEW'); // equal timing

            return $fail('That email and password don’t match.');
        }
        if ($user->status === 'disabled') {
            return $fail('This account is turned off. Ask your admin.');
        }
        if ($user->isLocked()) {
            return $this->toLocked($request, $user);
        }
        if (! Hash::check($data['password'], $user->password)) {
            $user->increment('failed_logins');
            Audit::log('signin.failed', 'signin', $user, after: ['attempts' => $user->failed_logins], actorId: $user->id, actorType: 'user');
            if ($user->failed_logins >= (int) Settings::get('lockout_attempts')) {
                $user->forceFill(['locked_until' => now()->addMinutes((int) Settings::get('lockout_minutes')), 'failed_logins' => 0])->save();
                Audit::log('signin.locked', 'security', $user, after: ['until' => $user->locked_until->toIso8601String()], actorId: $user->id, actorType: 'system');
                rescue(fn () => Mail::to($user->email)->send(Templates::mail('lockout', null, ['name' => $user->name, 'minutes' => Settings::get('lockout_minutes')], $user->locale) ?? new LockoutMail($user)), report: true);

                return $this->toLocked($request, $user);
            }

            return $fail('That email and password don’t match.');
        }

        $request->session()->regenerate();
        $request->session()->put(['login.user_id' => $user->id, 'login.remember' => $request->boolean('remember')]);
        $request->session()->forget('login.amr'); // first factor = password
        if ($user->must_change_password) {
            // An admin set a temporary password: choose your own before going anywhere (SPEC-signup.md).
            return redirect()->route('login.new-password');
        }

        return $this->afterPassword($request, $user);
    }

    /**
     * "Too many tries". The pause time is the person's own lock (set in the session by toLocked() on the redirect that
     * brought them here), so the page only counts down for someone who was just turned away; opened directly it shows
     * no timer and reveals nothing about any account.
     */
    public function locked(Request $request)
    {
        $until = (int) $request->session()->get('login.locked_until');
        $seconds = $until > time() ? $until - time() : null;

        return view('auth.locked', ['theme' => $this->theme($request), 'seconds' => $seconds, 'minutes' => (int) Settings::get('lockout_minutes')]);
    }

    public function logout(Request $request)
    {
        Sso::endFamily($request);
        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
