<?php

namespace App\Http\Controllers\Auth;

use App\Services\Audit;
use App\Services\Passwords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** After signing in with a temporary password an admin set: choose your own, then carry on (2-step, the app). */
class NewPasswordController
{
    use Concerns;

    public function show(Request $request)
    {
        $user = $this->waiting($request);
        if (! $user) {
            return redirect()->route('login');
        }

        return view('auth.new-password', ['theme' => $this->theme($request), 'user' => $user]);
    }

    public function store(Request $request)
    {
        $user = $this->waiting($request);
        if (! $user) {
            return redirect()->route('login');
        }
        $data = $request->validate(['password' => Passwords::rules()]);
        if (Hash::check($data['password'], $user->password)) {
            return back()->withErrors(['password' => 'Choose a new password, not the temporary one.']);
        }
        $user->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();
        Audit::log('security.password_changed', 'security', $user, after: ['from_temporary' => true], actorId: $user->id, actorType: 'user');

        return $this->afterPassword($request, $user->fresh());
    }

    /** The person who just passed the password step with a temporary password, if any. */
    private function waiting(Request $request)
    {
        $id = $request->session()->get('login.user_id');
        $user = $id ? \App\Models\User::find($id) : null;

        return $user && $user->must_change_password && $user->status === 'active' ? $user : null;
    }
}
