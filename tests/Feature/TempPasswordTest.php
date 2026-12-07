<?php

namespace Tests\Feature;

use App\Mail\TempPasswordMail;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Invites;
use App\Services\TwoFactor;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/** An admin sets a temporary password; the person must choose their own at the next sign-in. */
class TempPasswordTest extends ClauthTestCase
{
    private User $owner;

    private User $grace;

    private const TEMP = 'Temp-Pass-4821-xyz';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
        $this->owner = $this->makeUser('owner@clauth.test', ['name' => 'William', 'clauth_role' => 'owner']);
        $this->grace = $this->makeUser('grace@cakesbygrace.ph', ['name' => 'Grace']);
        $this->grace->organizations()->attach($this->cbg->id, ['role' => 'admin', 'joined_at' => now()]);
        foreach ([$this->owner, $this->grace] as $u) {
            $u->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        }
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withSession(['auth.mfa' => true]);
    }

    private function set(User $by, User $who, string $pw = self::TEMP)
    {
        return $this->as($by)->post('/admin/users/'.$who->id.'/temp-password', ['password' => $pw, 'password_confirmation' => $pw]);
    }

    public function test_owner_sets_one_for_an_invited_person_who_then_joins_and_must_change_it(): void
    {
        [$invite] = Invites::create(['name' => 'Mona', 'email' => 'mona@alabapparel.com', 'organization_id' => $this->alab->id,
            'grants' => [], 'profiles' => []], $this->owner);
        $mona = User::firstWhere('email', 'mona@alabapparel.com') ?? $this->makeUser('mona@alabapparel.com', ['status' => 'invited', 'password' => null]);
        $this->assertSame('invited', $mona->status);

        $this->as($this->owner)->get('/admin/users/'.$mona->id)->assertOk()->assertSee('Set temporary password');
        $this->set($this->owner, $mona, 'short')->assertSessionHasErrors('password');
        $this->set($this->owner, $mona)->assertSessionHasNoErrors();
        $mona->refresh();
        $this->assertSame(['active', true], [$mona->status, $mona->must_change_password]);
        $this->assertTrue(Hash::check(self::TEMP, $mona->password));
        $this->assertNotNull($invite->fresh()->accepted_at, 'the invite is completed');
        $this->assertSame('member', $mona->orgRole($this->alab->id));
        Mail::assertSent(TempPasswordMail::class, fn ($m) => $m->hasTo('mona@alabapparel.com'));
        Mail::assertNotSent(TempPasswordMail::class, fn ($m) => str_contains($m->render(), self::TEMP));
        $this->assertTrue(AuditEvent::where('event', 'security.temp_password_set')->where('subject_id', $mona->id)->exists());

        // Sign in with it: must choose a new one before anything else.
        auth()->logout();
        $this->flushSession();
        $this->keep($this->post('/login', ['email' => 'mona@alabapparel.com', 'password' => self::TEMP]))->assertRedirect('/login/new-password');
        $this->assertGuest();
        $this->keep($this->get('/login/2fa'));
        $this->assertGuest();
        $this->keep($this->get('/login/new-password'))->assertOk()->assertSee('Choose your own password');
        $this->keep($this->post('/login/new-password', ['password' => self::TEMP, 'password_confirmation' => self::TEMP]))->assertSessionHasErrors('password');
        $this->keep($this->post('/login/new-password', ['password' => 'mona chose this one', 'password_confirmation' => 'mona chose this one']))->assertRedirect();
        $this->assertAuthenticatedAs($mona);
        $mona->refresh();
        $this->assertFalse($mona->must_change_password);
        $this->assertTrue(Hash::check('mona chose this one', $mona->password));
    }

    public function test_org_admin_only_for_people_only_in_their_organization(): void
    {
        $ana = $this->makeUser('ana@cakesbygrace.ph', ['name' => 'Ana']);
        $ana->organizations()->attach($this->cbg->id, ['role' => 'member', 'joined_at' => now()]);
        $this->set($this->grace, $ana)->assertSessionHasNoErrors();
        $this->assertTrue($ana->fresh()->must_change_password);

        $ben = $this->makeUser('ben@cakesbygrace.ph', ['name' => 'Ben']);
        $ben->organizations()->attach([$this->cbg->id => ['role' => 'member', 'joined_at' => now()], $this->alab->id => ['role' => 'member', 'joined_at' => now()]]);
        $this->as($this->grace)->get('/admin/users/'.$ben->id)->assertOk()->assertDontSee('Set temporary password');
        $this->set($this->grace, $ben)->assertSessionHasErrors('temp_password');
        $this->assertFalse($ben->fresh()->must_change_password);
        $this->set($this->owner, $ben)->assertSessionHasNoErrors();   // a Clauth owner can
    }

    public function test_never_for_admins_or_yourself(): void
    {
        $this->set($this->owner, $this->grace)->assertSessionHasErrors('temp_password');
        $this->set($this->grace, $this->grace)->assertSessionHasErrors('temp_password');
        [$invite] = Invites::create(['name' => 'Boss', 'email' => 'boss@alabapparel.com', 'organization_id' => $this->alab->id,
            'org_role' => 'admin', 'grants' => [], 'profiles' => []], $this->owner);
        $boss = User::firstWhere('email', 'boss@alabapparel.com');
        $this->set($this->owner, $boss)->assertSessionHasErrors('temp_password');
        $this->assertNull($invite->fresh()->accepted_at);
    }
}
