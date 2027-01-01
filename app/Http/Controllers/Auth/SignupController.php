<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Services\OneTimeCodes;
use App\Services\Passwords;
use App\Services\SigninPolicies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Self sign-up with a password, two ways. The person always proves their email with a one-time code. (Signing up with
 * Google or Facebook follows the same rules: ProviderSignupController.)
 * - App sign-up: the app's sign-in policy says registration: open (SPEC-platform §8.1). They join the app's
 *   organization with the policy's access profile; only email domains on the policy's list when it has one.
 * - Account sign-up (SPEC-signup.md): anywhere else, when Settings › account_signup is on. Just a Clauth account, in
 *   no organization: it opens no app until an organization invites them or their own organization is approved. From
 *   an invite-only app they then land on "ask for access / set up your organization".
 */
class SignupController
{
    use Concerns, CreatesAccounts;

    /** [app or null, its rules or null, 'app'|'account'] */
    private function rules(Request $request): array
    {
        $app = $this->flowApp($request);
        $mode = $this->signupMode($app);
        abort_unless($mode, 404);

        return $mode === 'app' ? [$app, SigninPolicies::rules($app), $mode] : [$app && ! $app->isSuspended() ? $app : null, null, $mode];
    }

    public function show(Request $request)
    {
        [$app, $r, $mode] = $this->rules($request);

        return view('auth.signup', ['theme' => $this->theme($request), 'app' => $app, 'mode' => $mode, 'domains' => $r['open_domains'] ?? [],
            'pending' => $request->session()->get('signup.pending')] + $this->providerButtons($request, $app));
    }

    public function store(Request $request)
    {
        [$app, $r, $mode] = $this->rules($request);
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:190', 'password' => Passwords::rules(), 'terms' => 'accepted']);
        $email = mb_strtolower(trim($data['email']));
        if ($msg = $this->signupRefused($app, $r, $mode, $email)) {
            return back()->withInput()->withErrors(['email' => $msg]);
        }
        if ($msg = $this->tooManyFromDomain($email)) {
            return back()->withInput()->withErrors(['email' => $msg]);
        }
        // Same answer whether or not the address already has an account: the code email says which.
        if (! User::where('email', $email)->exists()) {
            try {
                $err = OneTimeCodes::send('email', $email, 'signup', $request->ip());
            } catch (\Throwable $e) {
                report($e);
                $err = 'We couldn’t send the email. Try again.';
            }
            if ($err) {
                return back()->withInput()->withErrors(['email' => $err]);
            }
        }
        $request->session()->put('signup.pending', ['name' => $data['name'], 'email' => $email, 'hash' => Hash::make($data['password']), 'app' => $app?->key, 'mode' => $mode]);

        return redirect()->route('signup');
    }

    public function verify(Request $request)
    {
        [$app, $r, $mode] = $this->rules($request);
        $p = $request->session()->get('signup.pending');
        if (! $p || ($p['app'] ?? null) !== $app?->key || ($p['mode'] ?? 'app') !== $mode) {
            return redirect()->route('signup');
        }
        if (User::where('email', $p['email'])->exists()) {
            $request->session()->forget('signup.pending');

            return redirect()->route('login')->withErrors(['email' => 'You already have an account. Sign in instead.']);
        }
        if (! OneTimeCodes::verify('email', $p['email'], 'signup', (string) $request->input('code'))) {
            return back()->withErrors(['code' => 'That code isn’t right, or it expired.']);
        }
        $request->session()->forget('signup.pending');
        // The "hashed" cast keeps an already-hashed value as it is (the password never sat in the session in clear).
        $user = $this->createAccount($app, $r, $mode, ['email' => $p['email'], 'name' => $p['name'], 'password' => $p['hash']], []);

        return $this->enter($request, $user, $app, $mode, ['pwd'], null);
    }
}
