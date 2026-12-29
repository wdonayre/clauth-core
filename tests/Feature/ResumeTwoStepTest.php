<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PendingTwoStep;
use App\Services\TwoFactor;
use Illuminate\Http\Request;

/** Password accepted, then back to the app and its sign-in button again: continue at the 2-step code (PendingTwoStep). */
class ResumeTwoStepTest extends ClauthTestCase
{
    private function atTheCodePage(): User
    {
        $user = $this->makeUser();
        $user->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => ['aaaaa-bbbbb']])->save();
        $this->grant($user, $this->cbg, 'finance');
        $this->authorizeCode()->assertRedirect(route('login'));
        $this->keep($this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]))->assertRedirect(route('login.mfa'));

        return $user;
    }

    public function test_pressing_sign_in_again_continues_at_the_code_and_returns_to_the_app(): void
    {
        $this->atTheCodePage();
        $this->authorizeCode()->assertRedirect(route('login.mfa'));
        $this->assertGuest();
        $this->keep($this->get('/login/2fa'))->assertOk()->assertSee('Not you?');

        // The newest request is the one that is finished, and only after the code.
        $r = $this->keep($this->post('/login/2fa', ['recovery_code' => 'aaaaa-bbbbb']));
        $r = $this->keep($this->get($r->headers->get('Location')));
        $this->assertStringStartsWith(self::REDIRECT.'?code=', (string) $r->headers->get('Location'));
        $r->assertSessionMissing('login.two_step');
    }

    public function test_a_wrong_code_does_not_get_in(): void
    {
        $this->atTheCodePage();
        $this->authorizeCode()->assertRedirect(route('login.mfa'));
        $this->keep($this->post('/login/2fa', ['recovery_code' => 'wrong-codes']))->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_after_ten_minutes_the_password_is_asked_again(): void
    {
        $this->atTheCodePage();
        $this->travel(11)->minutes();
        $this->authorizeCode()->assertRedirect(route('login'));
    }

    public function test_not_you_goes_back_to_the_password_page(): void
    {
        $this->atTheCodePage();
        $this->keep($this->post('/logout'));
        $this->authorizeCode()->assertRedirect(route('login'));
    }

    public function test_an_account_turned_off_or_locked_meanwhile_is_not_resumed(): void
    {
        $user = $this->atTheCodePage();
        $user->forceFill(['locked_until' => now()->addMinutes(5)])->save();
        $this->authorizeCode()->assertRedirect(route('login'));
        $user->forceFill(['locked_until' => null, 'status' => 'disabled'])->save();
        $this->authorizeCode()->assertRedirect(route('login'));
    }

    public function test_another_kind_of_sign_in_started_since_is_not_mixed_up(): void
    {
        $user = $this->atTheCodePage();
        $request = Request::create('/oauth/authorize');
        $request->setLaravelSession($session = $this->app['session']->driver('array'));
        $session->put('login.user_id', $user->id);
        PendingTwoStep::start($request, $user);
        $this->assertTrue(PendingTwoStep::resumable($request, $this->xp));

        $session->put('login.amr', ['fed']); // same person, now through Google
        $this->assertFalse(PendingTwoStep::resumable($request, $this->xp));
        $session->forget('login.amr');
        $session->put('login.user_id', $this->makeUser('other@cakesbygrace.ph')->id); // someone else
        $this->assertFalse(PendingTwoStep::resumable($request, $this->xp));
    }

    public function test_prompt_none_and_prompt_login_keep_their_meaning(): void
    {
        $this->atTheCodePage();
        $silent = $this->authorizeCode(extra: ['prompt' => 'none']);
        $this->assertSame('login_required', $silent[3]['error'] ?? null);
        $this->authorizeCode(extra: ['prompt' => 'login'])->assertRedirect(route('login'));
    }
}
