<?php

namespace App\Services;

use App\Models\Application;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Password accepted, 2-step code still to come. Someone who goes back to the app and presses its sign-in button again
 * continues at the code instead of the password page. Only for a few minutes, only in the same browser session, and the
 * code itself is always still asked for.
 */
class PendingTwoStep
{
    public const KEY = 'login.two_step';

    public const MINUTES = 10;

    public static function start(Request $request, User $user): void
    {
        $request->session()->put(self::KEY, ['user' => $user->id, 'at' => now()->timestamp]);
    }

    public static function resumable(Request $request, ?Application $app): bool
    {
        $p = $request->session()->get(self::KEY);
        // Another sign-in (Google, a code, an invite) may have started since: then this one no longer counts.
        if (! is_array($p) || $p['user'] !== $request->session()->get('login.user_id') || $request->session()->has('login.amr')
            || $p['at'] < now()->timestamp - self::MINUTES * 60 || ! SigninPolicies::rules($app)['password']) {
            return false;
        }
        $user = User::find($p['user']);

        return $user && $user->status === 'active' && ! $user->isLocked() && ! $user->must_change_password && $user->hasSecondFactor();
    }
}
