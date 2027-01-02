<?php

namespace Tests\Feature;

use App\Mail\LoginCodeMail;
use App\Models\AccessProfile;
use App\Models\AppDomain;
use App\Models\Connection;
use App\Models\Grant;
use App\Models\SigninPolicy;
use App\Models\SocialIdentity;
use App\Models\User;
use App\Services\Domains;
use App\Services\Settings;
use App\Services\SigninPolicies;
use App\Services\TwoFactor;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;

/** Signing up with Google or Facebook, proving Facebook's email with a code, and Facebook's data deletion callback. */
class ProviderSignupTest extends ClauthTestCase
{
    private const MAIN = 'https://auth.test';

    private array $fb = ['id' => 'fb-1', 'name' => 'Maria FB', 'email' => 'maria@cakesbygrace.ph'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
        config(['clauth.issuer' => self::MAIN, 'app.url' => self::MAIN, 'services.google.client_id' => 'g', 'services.google.client_secret' => 's']);
        Connection::create(['type' => 'meta', 'key' => 'facebook', 'name' => 'Facebook', 'status' => 'active', 'config' => ['client_id' => 'fa', 'client_secret' => 'fs', 'show_button' => true]]);
        Http::fake([
            'https://graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['access_token' => 'fbt']),
            'https://graph.facebook.com/v27.0/me*' => fn () => Http::response($this->fb),
        ]);
    }

    /** Through Google, from the sign-in page to Clauth's callback. */
    private function google(string $id, string $email, bool $verified = true, string $query = '')
    {
        $driver = Mockery::mock();
        $driver->shouldReceive('redirectUrl', 'scopes', 'with')->andReturnSelf();
        $driver->shouldReceive('redirect')->andReturn(redirect()->away('https://accounts.google.com/'));
        $driver->shouldReceive('user')->andReturn((new GoogleUser)->setRaw(['email_verified' => $verified])->map(['id' => $id, 'email' => $email, 'name' => 'Maria G']));
        $factory = Mockery::mock(Factory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($driver);
        Socialite::swap($factory);
        $this->keep($this->get(self::MAIN."/login/google$query"))->assertRedirect('https://accounts.google.com/');

        return $this->keep($this->get(self::MAIN.'/login/google/callback'));
    }

    private function facebook()
    {
        $r = $this->keep($this->get(self::MAIN.'/login/c/facebook'));
        parse_str((string) parse_url((string) $r->headers->get('Location'), PHP_URL_QUERY), $q);

        return $this->keep($this->get(self::MAIN.'/login/c/facebook/callback?'.http_build_query(['state' => $q['state'], 'code' => 'abc'])));
    }

    private function create(array $over = [])
    {
        return $this->keep($this->post(self::MAIN.'/signup/provider', $over + ['name' => 'Maria Santos', 'terms' => '1']));
    }

    private function prove(string $email)
    {
        $this->keep($this->post(self::MAIN.'/signup/provider/email', ['email' => $email]))->assertRedirect(self::MAIN.'/signup/provider');
        $code = null;
        Mail::assertSent(LoginCodeMail::class, function ($m) use (&$code, $email) {
            $m->hasTo($email) && $code = $m->code;

            return $m->hasTo($email);
        });

        return $this->keep($this->post(self::MAIN.'/signup/provider/code', ['code' => $code]));
    }

    private function openXpenses(array $rules = []): void
    {
        $p = AccessProfile::create(['organization_id' => $this->cbg->id, 'key' => 'guest', 'name' => 'Guest']);
        DB::table('access_profile_roles')->insert(['access_profile_id' => $p->id, 'app_id' => $this->xp->id, 'app_role_id' => $this->role('member')->id]);
        SigninPolicy::create(['app_id' => $this->xp->id, 'version' => 1, 'rules' => $rules + ['registration' => 'open', 'open_profile' => 'guest'] + SigninPolicies::DEFAULTS]);
    }

    public function test_sign_up_page_offers_the_buttons(): void
    {
        $this->get(self::MAIN.'/signup')->assertOk()->assertSee('Continue with Google')->assertSee('Continue with Facebook')->assertSee('or with email');
    }

    public function test_sign_in_page_puts_email_first_and_the_buttons_below(): void
    {
        $this->get(self::MAIN.'/login')->assertOk()
            ->assertSeeInOrder(['name="email"', 'name="password"', 'type="submit"', 'class="or"', 'Continue with Google', 'Continue with Facebook', 'New here?'], false);
    }

    public function test_google_creates_an_account_after_name_and_terms(): void
    {
        $this->google('g-1', 'new@gmail.com')->assertRedirect(self::MAIN.'/signup/provider');
        $this->assertSame(0, User::count(), 'nothing is created before the person agrees');
        $this->get(self::MAIN.'/signup/provider')->assertOk()->assertSee('Create your account')->assertSee('Maria G')->assertSee('new@gmail.com');
        $this->create(['terms' => null])->assertSessionHasErrors('terms');
        $this->create()->assertRedirect(self::MAIN.'/welcome');
        $u = User::firstWhere('email', 'new@gmail.com');
        $this->assertAuthenticatedAs($u);
        $this->assertNull($u->password);
        $this->assertSame(['fed'], session('auth.amr'));
        $this->assertSame('google', session('auth.via'));
        $this->assertSame(0, $u->organizations()->count());
        $this->assertDatabaseHas('social_identities', ['user_id' => $u->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        Mail::assertNotSent(LoginCodeMail::class);

        // Next time it just signs in.
        auth()->logout();
        $this->flushSession();
        $this->google('g-1', 'new@gmail.com')->assertRedirect(self::MAIN.'/account');
        $this->assertAuthenticatedAs($u);
    }

    public function test_the_email_cannot_be_swapped_when_creating(): void
    {
        $this->google('g-1', 'new@gmail.com');
        $this->create(['email' => 'boss@cakesbygrace.ph']);
        $this->assertSame(['new@gmail.com'], User::pluck('email')->all());
        // And nothing can be created without coming back from a provider, or before the email is proved.
        auth()->logout();
        $this->flushSession();
        $this->create()->assertRedirect(self::MAIN.'/login');
        $this->facebook();
        $this->create()->assertRedirect(self::MAIN.'/signup/provider');
        $this->assertSame(1, User::count());
    }

    public function test_open_app_sign_up_from_the_apps_own_domain_joins_and_returns_there(): void
    {
        $this->openXpenses();
        $d = AppDomain::create(['host' => 'auth.xpenses.test', 'organization_id' => $this->cbg->id, 'trusted' => true,
            'verify_token' => Str::lower(Str::random(32)), 'status' => 'active', 'active_at' => now()]);
        $d->apps()->attach($this->xp->id);
        Domains::flush($d->host);

        $this->google('g-1', 'new@gmail.com', query: '?back=auth.xpenses.test&app=xpenses')->assertRedirect(self::MAIN.'/signup/provider');
        $this->get(self::MAIN.'/signup/provider')->assertSee('sign in to Xpenses');
        $this->create()->assertRedirect('https://auth.xpenses.test/login?sso=1');
        $u = User::firstWhere('email', 'new@gmail.com');
        $this->assertTrue($u->organizations()->whereKey($this->cbg->id)->exists());
        $this->assertSame($this->role('member')->id, Grant::where('user_id', $u->id)->where('app_id', $this->xp->id)->value('app_role_id'));
    }

    public function test_open_app_domain_list_still_applies(): void
    {
        $this->openXpenses(['open_domains' => ['cakesbygrace.ph']]);
        $this->withSession(['login.app_key' => 'xpenses']);
        $this->google('g-1', 'new@gmail.com');
        $this->get(self::MAIN.'/signup/provider')->assertSee('only open to addresses at cakesbygrace.ph');
        $this->create()->assertSessionHasErrors('name');
        $this->assertSame(0, User::count());
    }

    public function test_facebook_email_is_proved_before_an_account_is_created(): void
    {
        $this->facebook()->assertRedirect(self::MAIN.'/signup/provider');
        $this->get(self::MAIN.'/signup/provider')->assertSee('Confirm your email')->assertSee('maria@cakesbygrace.ph');
        $this->keep($this->post(self::MAIN.'/signup/provider/email', ['email' => 'maria@cakesbygrace.ph']));
        $this->keep($this->post(self::MAIN.'/signup/provider/code', ['code' => '000000']))->assertSessionHasErrors('code');
        $this->create();
        $this->assertSame(0, User::count());
        $this->prove('maria@cakesbygrace.ph')->assertRedirect(self::MAIN.'/signup/provider');
        $this->create()->assertRedirect(self::MAIN.'/welcome');
        $this->assertDatabaseHas('social_identities', ['provider' => 'facebook', 'provider_id' => 'fb-1']);
    }

    public function test_facebook_without_an_email_asks_for_one(): void
    {
        unset($this->fb['email']);
        $this->facebook()->assertRedirect(self::MAIN.'/signup/provider');
        $this->prove('phone.only@gmail.com');
        $this->create();
        $this->assertDatabaseHas('users', ['email' => 'phone.only@gmail.com']);
        $this->assertDatabaseHas('social_identities', ['provider_id' => 'fb-1', 'email' => null]);
    }

    public function test_proving_the_email_of_an_existing_account_links_facebook_and_keeps_two_step(): void
    {
        $u = $this->makeUser();
        $u->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        Settings::set(['account_signup' => false]); // linking isn't signing up
        $this->facebook()->assertRedirect(self::MAIN.'/signup/provider');
        $this->prove('maria@cakesbygrace.ph')->assertRedirect(self::MAIN.'/login/2fa');
        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count(), 'not before the 2-step code');
        $this->keep($this->post(self::MAIN.'/login/2fa', ['code' => TwoFactor::engine()->getCurrentOtp($u->two_factor_secret)]));
        $this->assertAuthenticatedAs($u);
        $this->assertDatabaseHas('social_identities', ['user_id' => $u->id, 'provider' => 'facebook', 'provider_id' => 'fb-1']);
        $this->assertSame(1, User::count());
    }

    public function test_admins_disabled_and_invited_people_are_not_linked_by_a_code(): void
    {
        $admin = $this->makeUser();
        $admin->organizations()->attach($this->cbg->id, ['role' => 'owner', 'joined_at' => now()]);
        $this->makeUser('bo@cakesbygrace.ph', ['status' => 'disabled']);
        $this->makeUser('ana@cakesbygrace.ph', ['status' => 'invited', 'password' => null]);
        foreach (['maria' => 'link_after', 'bo' => 'disabled', 'ana' => 'invited'] as $who => $error) {
            $this->flushSession();
            $this->fb['email'] = "$who@cakesbygrace.ph";
            $this->facebook();
            $this->prove("$who@cakesbygrace.ph")->assertRedirect(self::MAIN."/login?social_error=$error");
        }
        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());
    }

    public function test_facebooks_email_has_to_be_the_accounts_email(): void
    {
        $bo = $this->makeUser('bo@cakesbygrace.ph');
        $this->facebook();
        $this->keep($this->get(self::MAIN.'/signup/provider'))->assertSee('It has to match.')->assertDontSee('Use the email it');
        $this->keep($this->post(self::MAIN.'/signup/provider/email', ['email' => 'bo@cakesbygrace.ph']))->assertSessionHasErrors('email');
        Mail::assertNotSent(LoginCodeMail::class);

        // My account › Link Facebook is held to the same rule.
        $link = function () use ($bo) {
            $this->flushSession();
            $r = $this->keep($this->actingAs($bo)->get(self::MAIN.'/account/link/c/facebook'));
            parse_str((string) parse_url((string) $r->headers->get('Location'), PHP_URL_QUERY), $q);

            return $this->keep($this->get(self::MAIN.'/login/c/facebook/callback?'.http_build_query(['state' => $q['state'], 'code' => 'abc'])));
        };
        $link()->assertRedirect(self::MAIN.'/account')->assertSessionHasErrors('social');
        $this->assertSame(0, SocialIdentity::count());
        $this->fb['email'] = 'Bo@CakesByGrace.ph';
        $link()->assertSessionHasNoErrors();
        $this->assertSame($bo->id, SocialIdentity::sole()->user_id);

        // No email at Facebook: nothing to compare, and they are signed in already.
        SocialIdentity::query()->delete();
        unset($this->fb['email']);
        $link()->assertSessionHasNoErrors();
        $this->assertSame(1, SocialIdentity::count());
    }

    public function test_an_admins_facebook_is_linked_after_their_usual_sign_in(): void
    {
        $secret = TwoFactor::newSecret();
        $admin = $this->makeUser();
        $admin->organizations()->attach($this->cbg->id, ['role' => 'owner', 'joined_at' => now()]);
        $admin->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->facebook();
        $this->prove('maria@cakesbygrace.ph')->assertRedirect(self::MAIN.'/login?social_error=link_after');
        $this->keep($this->get(self::MAIN.'/login?social_error=link_after'))->assertSee('we need your usual sign-in once');
        $this->keep($this->post(self::MAIN.'/login', ['email' => 'maria@cakesbygrace.ph', 'password' => self::PASSWORD]))->assertRedirect(self::MAIN.'/login/2fa');
        $this->assertSame(0, SocialIdentity::count(), 'not before 2-step');
        $this->keep($this->post(self::MAIN.'/login/2fa', ['code' => TwoFactor::engine()->getCurrentOtp($secret)]))->assertRedirect();
        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseHas('social_identities', ['user_id' => $admin->id, 'provider' => 'facebook', 'provider_id' => 'fb-1']);
        $this->keep($this->get(self::MAIN.'/account'))->assertSee('Facebook linked.');
    }

    public function test_a_waiting_facebook_is_not_linked_to_someone_else_who_signs_in(): void
    {
        $admin = $this->makeUser();
        $admin->organizations()->attach($this->cbg->id, ['role' => 'owner', 'joined_at' => now()]);
        $other = $this->makeUser('bo@cakesbygrace.ph');
        $this->facebook();
        $this->prove('maria@cakesbygrace.ph');
        $this->keep($this->post(self::MAIN.'/login', ['email' => 'bo@cakesbygrace.ph', 'password' => self::PASSWORD]));
        $this->assertAuthenticatedAs($other);
        $this->assertSame(0, SocialIdentity::count());
        $this->assertNull(session('login.link_after'));
    }

    private function adminWithTwoStep(): User
    {
        $u = $this->makeUser('maria@cakesbygrace.ph', ['clauth_role' => 'owner']);
        $u->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $u;
    }

    public function test_linked_google_or_facebook_skips_two_step_when_the_setting_is_on(): void
    {
        $u = $this->adminWithTwoStep();
        SocialIdentity::create(['user_id' => $u->id, 'provider' => 'facebook', 'provider_id' => 'fb-1']);
        SocialIdentity::create(['user_id' => $u->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        $this->facebook()->assertRedirect(self::MAIN.'/login/2fa'); // off by default
        $this->assertGuest();
        Settings::set(['provider_skips_two_step' => true]);
        foreach (['facebook', 'google'] as $p) {
            $this->flushSession();
            ($p === 'facebook' ? $this->facebook() : $this->google('g-1', 'maria@cakesbygrace.ph'))->assertRedirect(self::MAIN.'/account');
            $this->assertAuthenticatedAs($u);
            $this->assertSame(['fed'], session('auth.amr'), 'apps are told it was a provider, not a 2-step code');
            $this->keep($this->get(self::MAIN.'/admin'))->assertOk();
            auth()->logout();
        }
        // A password still needs the code.
        $this->flushSession();
        $this->keep($this->post(self::MAIN.'/login', ['email' => 'maria@cakesbygrace.ph', 'password' => self::PASSWORD]))->assertRedirect(self::MAIN.'/login/2fa');
    }

    public function test_a_new_link_still_needs_the_code_once_even_when_two_step_is_skipped(): void
    {
        Settings::set(['provider_skips_two_step' => true]);
        $u = $this->makeUser();
        $u->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        foreach ([1, 2] as $try) { // giving up at the code and trying again doesn't get past it
            $this->flushSession();
            $this->google('g-1', 'maria@cakesbygrace.ph')->assertRedirect(self::MAIN.'/login/2fa');
            $this->assertGuest();
            $this->assertSame(0, SocialIdentity::count());
        }
        $this->keep($this->post(self::MAIN.'/login/2fa', ['code' => TwoFactor::engine()->getCurrentOtp($u->two_factor_secret)]));
        $this->assertDatabaseHas('social_identities', ['user_id' => $u->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        auth()->logout();
        $this->flushSession();
        $this->google('g-1', 'maria@cakesbygrace.ph')->assertRedirect(self::MAIN.'/account');
    }

    public function test_an_organizations_own_provider_never_skips_two_step(): void
    {
        Settings::set(['provider_skips_two_step' => true]);
        $c = Connection::firstWhere('key', 'facebook');
        $this->assertTrue(\App\Services\Connections::skipsTwoStep('facebook', $c));
        $c->organization_id = $this->cbg->id;
        $this->assertFalse(\App\Services\Connections::skipsTwoStep('facebook', $c));
        $this->assertFalse(\App\Services\Connections::skipsTwoStep('okta', new Connection(['type' => 'oidc'])));
    }

    public function test_sign_up_closed_turns_new_people_away(): void
    {
        Settings::set(['account_signup' => false]);
        $this->google('g-1', 'new@gmail.com')->assertRedirect(self::MAIN.'/login?social_error=no_account');
        $this->flushSession();
        $this->facebook()->assertRedirect(self::MAIN.'/login?social_error=no_account');
    }

    public function test_console_shows_what_to_paste_into_meta(): void
    {
        $owner = $this->makeUser('owner@clauth.test', ['clauth_role' => 'owner']);
        $owner->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($owner)->withSession(['auth.mfa' => true])->get(self::MAIN.'/admin/orgs/platform/connections')->assertOk()
            ->assertSee(self::MAIN.'/login/c/facebook/callback')->assertSee(self::MAIN.'/login/c/facebook/data-deletion')->assertSee('#facebook');
    }

    public function test_facebook_data_deletion_callback(): void
    {
        $u = $this->makeUser();
        SocialIdentity::create(['user_id' => $u->id, 'provider' => 'facebook', 'provider_id' => 'fb-1', 'email' => 'maria@cakesbygrace.ph']);
        $b = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $payload = $b(json_encode(['algorithm' => 'HMAC-SHA256', 'user_id' => 'fb-1']));
        $url = self::MAIN.'/login/c/facebook/data-deletion';
        $this->post($url, ['signed_request' => $b(hash_hmac('sha256', $payload, 'wrong', true)).'.'.$payload])->assertStatus(400);
        $this->post($url, [])->assertStatus(400);
        $this->assertSame(1, SocialIdentity::count());

        $r = $this->post($url, ['signed_request' => $b(hash_hmac('sha256', $payload, 'fs', true)).'.'.$payload])->assertOk();
        $this->assertSame(0, SocialIdentity::count());
        $this->assertSame(1, User::count(), 'the Clauth account stays');
        $this->get($r->json('url'))->assertOk()->assertSee('Your Facebook data was deleted')->assertSee($r->json('confirmation_code'));
        $this->get(self::MAIN.'/data-deletion')->assertOk()->assertSee('Delete your whole account');
        $this->get(self::MAIN.'/data-deletion?ref=nope')->assertOk()->assertSee('can’t find that reference');
    }
}
