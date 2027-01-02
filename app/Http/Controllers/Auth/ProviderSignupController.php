<?php

namespace App\Http\Controllers\Auth;

use App\Models\Application;
use App\Models\Connection;
use App\Models\SocialIdentity;
use App\Models\User;
use App\Services\Connections;
use App\Services\OneTimeCodes;
use App\Services\SigninPolicies;
use Illuminate\Http\Request;

/**
 * Someone came back from Google, Facebook or another platform provider and no Clauth account is linked to it yet
 * (Federated::toProviderSignup put what the provider said in the session). Always on the main domain.
 *
 *   1. Email: only when the provider doesn't vouch for it (Facebook never does, and may not have one): a code proves it.
 *   2. The proved address already has an account: link the provider and sign in, 2-step as usual. People who
 *      manage an organization sign in their usual way first (a code isn't enough); completeLogin then links it.
 *   3. Nobody has it: name + terms, then the account is created under the same rules as sign-up with a password.
 *
 * Nothing is created before step 3, so a wrong click ("I have an account with another email") leaves nothing behind.
 */
class ProviderSignupController
{
    use CreatesAccounts, Federated;

    private const MINUTES = 30;

    /** Session: a proved provider account waiting for its owner's usual sign-in (completeLogin links it). */
    public const LINK_AFTER = 'login.link_after';

    /** What the provider said, while it's still fresh; null = start again. */
    private function pending(Request $request): ?array
    {
        $p = $request->session()->get('signup.provider');
        if (! $p || time() - $p['at'] > self::MINUTES * 60) {
            $request->session()->forget('signup.provider');

            return null;
        }

        return $p;
    }

    private function app(array $p): ?Application
    {
        return $p['app'] ? Application::where('key', $p['app'])->first() : null;
    }

    private function startAgain()
    {
        return redirect()->route('login')->withErrors(['email' => 'That took too long. Please try again.']);
    }

    public function show(Request $request)
    {
        if (! $p = $this->pending($request)) {
            return $this->startAgain();
        }
        if (! $p['verified'] && $p['sent'] && $request->boolean('change')) {
            $p['sent'] = false;
            $request->session()->put('signup.provider', $p);
        }
        $app = $this->app($p);
        $mode = $this->signupMode($app);
        $step = $p['verified'] ? 'details' : ($p['sent'] ? 'code' : 'email');

        return view('auth.signup-provider', ['theme' => $this->theme($request), 'app' => $app, 'mode' => $mode, 'p' => $p, 'step' => $step,
            'locked' => Connections::emailMismatch($p['provider'], Connection::where('key', $p['provider'])->first(), $p['provider_email'], ''), // the address has to be the provider's own (Connections::emailMismatch)
            'refused' => $step === 'details' && $mode ? $this->signupRefused($app, $mode === 'app' ? SigninPolicies::rules($app) : null, $mode, $p['email']) : null]);
    }

    /** Step 1: send a code to the address. Says the same whether or not it has an account. */
    public function email(Request $request)
    {
        if (! $p = $this->pending($request)) {
            return $this->startAgain();
        }
        if ($p['verified']) {
            return redirect()->route('signup.provider');
        }
        $email = mb_strtolower(trim($request->validate(['email' => 'required|email|max:190'])['email']));
        if (Connections::emailMismatch($p['provider'], Connection::where('key', $p['provider'])->first(), $p['provider_email'], $email)) {
            return back()->withErrors(['email' => "Use the email on your {$p['label']} account: {$p['provider_email']}."]);
        }
        try {
            $err = OneTimeCodes::send('email', $email, 'provider-signup', $request->ip());
        } catch (\Throwable $e) {
            report($e);
            $err = 'We couldn’t send the email. Try again.';
        }
        if ($err) {
            return back()->withInput()->withErrors(['email' => $err]);
        }
        $request->session()->put('signup.provider', ['email' => $email, 'sent' => true] + $p);

        return redirect()->route('signup.provider');
    }

    /** Step 1, the code: the address is theirs. Link to the account that has it, or go on to create one. */
    public function code(Request $request)
    {
        if (! $p = $this->pending($request)) {
            return $this->startAgain();
        }
        if ($p['verified'] || ! $p['sent']) {
            return redirect()->route('signup.provider');
        }
        if (! OneTimeCodes::verify('email', $p['email'], 'provider-signup', (string) $request->input('code'))) {
            return back()->withErrors(['code' => 'That code isn’t right, or it expired.']);
        }
        $user = User::where('email', $p['email'])->first();
        if (! $user && $this->signupMode($this->app($p))) {
            $request->session()->put('signup.provider', ['verified' => true] + $p);

            return redirect()->route('signup.provider');
        }

        return $this->existing($request, $p, $user);
    }

    /** Step 3: create the account. */
    public function store(Request $request)
    {
        if (! $p = $this->pending($request)) {
            return $this->startAgain();
        }
        $app = $this->app($p);
        $mode = $this->signupMode($app);
        if (! $p['verified'] || ! $mode) {
            return $p['verified'] ? $this->existing($request, $p, null) : redirect()->route('signup.provider');
        }
        $data = $request->validate(['name' => 'required|string|max:120', 'terms' => 'accepted']);
        // Made in the meantime (another tab, a double click): the address is proved, so it's the same person.
        if (($user = User::where('email', $p['email'])->first()) || SocialIdentity::where('provider', $p['provider'])->where('provider_id', $p['id'])->exists()) {
            return $this->existing($request, $p, $user);
        }
        $rules = $mode === 'app' ? SigninPolicies::rules($app) : null;
        if ($msg = $this->signupRefused($app, $rules, $mode, $p['email']) ?? $this->tooManyFromDomain($p['email'])) {
            return back()->withInput()->withErrors(['name' => $msg]);
        }
        $user = $this->createAccount($app, $rules, $mode, ['email' => $p['email'], 'name' => $data['name']],
            ['provider' => $p['provider'], 'provider_id' => $p['id'], 'email' => $p['provider_email']]);
        $request->session()->forget('signup.provider');
        $request->session()->put('login.via', $p['provider']);

        return $this->enter($request, $user, $app, $mode, ['fed'], $p['back']);
    }

    /** The proved address belongs to $user (or to nobody, and sign-up is closed). */
    private function existing(Request $request, array $p, ?User $user)
    {
        $request->session()->forget('signup.provider');
        $owner = SocialIdentity::where('provider', $p['provider'])->where('provider_id', $p['id'])->value('user_id');
        $fail = match (true) {
            ! $user => $owner ? 'failed' : 'no_account',
            $user->status === 'invited' => 'invited',
            $user->status === 'disabled' => 'disabled',
            $owner !== null && $owner !== $user->id => 'failed',
            default => null,
        };
        if ($fail) {
            return $this->federatedFail($p['back'], $fail);
        }
        if ($user->isLocked()) {
            return $this->toLocked($request, $user);
        }
        if ($owner === null && $user->isAdmin()) {
            $request->session()->put(self::LINK_AFTER, ['user_id' => $user->id, 'provider' => $p['provider'], 'label' => $p['label'], 'id' => $p['id'], 'email' => $p['provider_email'], 'at' => time()]);
            if ($p['back']) {
                $request->session()->put('url.intended', "https://{$p['back']}/login?sso=1");
            }

            return $this->federatedFail(null, 'link_after'); // on the main domain, where the session remembers it
        }

        return $this->federatedSignIn($request, $user, $p['provider'], $p['id'], $p['provider_email'], Connection::where('key', $p['provider'])->first(), $p['back']);
    }
}
