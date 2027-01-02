<?php

namespace Tests\Feature;

use App\Models\AppDomain;
use App\Services\Domains;
use Illuminate\Support\Str;

/** SPEC-branding §4.1: a sign-in address that carries its one app's own brand, set by the Clauth owner from the server. */
class AppBrandDomainTest extends ClauthTestCase
{
    private const HOST = 'auth.xpenses.test';

    private function domain(): AppDomain
    {
        $d = AppDomain::create(['host' => self::HOST, 'organization_id' => $this->cbg->id, 'trusted' => true,
            'verify_token' => Str::lower(Str::random(32)), 'status' => 'active', 'active_at' => now()]);
        $d->apps()->attach($this->xp->id);
        Domains::flush($d->host);

        return $d;
    }

    /** The sign-in page inside the app's sign-in, on the main address or a custom one. */
    private function loginPage(string $base): string
    {
        $this->flushSession();
        $this->get($base.'/oauth/authorize?'.http_build_query(['client_id' => $this->client->id, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'openid',
            'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']));

        return $this->withSession(['sso.checked' => true])->get($base.'/login')->assertOk()->getContent();
    }

    private function brandOn(): void
    {
        $this->artisan('clauth:domains', ['action' => 'brand', 'host' => self::HOST, '--panel' => '#121A2B', '--heading' => 'From oven to outlet.', '--text' => 'Orders and billing.'])->assertSuccessful();
    }

    public function test_the_address_carries_the_apps_brand_only_once_switched_on(): void
    {
        $this->domain();
        $this->assertSame('clauth', $this->getJson('/api/v1/brand?app=xpenses')->json('level'));
        $this->brandOn();
        $b = $this->getJson('/api/v1/brand?app=xpenses')->assertOk();
        $this->assertSame(['whitelabel', $this->xp->name, false], [$b->json('level'), $b->json('name'), $b->json('secured_by_clauth')]);

        $this->artisan('clauth:domains', ['action' => 'brand', 'host' => self::HOST, '--off' => true])->assertSuccessful();
        $this->assertSame('clauth', $this->getJson('/api/v1/brand?app=xpenses')->json('level'));
    }

    public function test_pages_on_the_address_never_say_clauth_and_the_main_address_is_unchanged(): void
    {
        $this->domain();
        $this->brandOn();
        $html = $this->loginPage('https://'.self::HOST);
        $this->assertStringNotContainsString('Clauth', $html);
        $this->assertStringNotContainsString($this->cbg->name, $html);
        foreach (['From oven to outlet.', 'Orders and billing.', 'background:#121A2B', 'Report this page'] as $seen) {
            $this->assertStringContainsString($seen, $html);
        }
        $this->assertStringContainsString('Powered by', $this->loginPage(rtrim(config('app.url'), '/')));
    }

    public function test_continue_with_clauth_shows_only_once_switched_on_and_below_the_form(): void
    {
        $this->domain();
        $this->artisan('clauth:domains', ['action' => 'clauth-button', 'host' => self::HOST])->assertFailed(); // no own brand yet
        $this->brandOn();
        $this->get('https://'.self::HOST.'/login/clauth')->assertNotFound();
        $this->artisan('clauth:domains', ['action' => 'clauth-button', 'host' => self::HOST])->assertSuccessful();
        $html = $this->loginPage('https://'.self::HOST);
        $this->assertStringContainsString('Continue with Clauth', $html);
        $this->assertGreaterThan(strpos($html, 'name="password"'), strpos($html, 'Continue with Clauth'));
        $this->assertStringNotContainsString('Continue with Clauth', $this->loginPage(rtrim(config('app.url'), '/')));

        $this->brandOn(); // changing the look keeps the button
        $this->assertTrue(AppDomain::first()->clauthButton());
        $this->artisan('clauth:domains', ['action' => 'clauth-button', 'host' => self::HOST, '--off' => true])->assertSuccessful();
        $this->assertStringNotContainsString('Clauth', $this->loginPage('https://'.self::HOST));
    }

    public function test_an_address_shared_by_two_apps_keeps_the_organizations_brand(): void
    {
        $d = $this->domain();
        $this->brandOn();
        $other = \App\Models\Application::where('id', '!=', $this->xp->id)->first()
            ?? tap($this->xp->replicate(['id'])->fill(['key' => 'second-app', 'name' => 'Second']))->save();
        $d->apps()->attach($other->id);
        Domains::flush($d->host);
        $this->assertSame('clauth', $this->getJson('/api/v1/brand?app=xpenses')->json('level'));
        $this->artisan('clauth:domains', ['action' => 'brand', 'host' => self::HOST])->assertFailed();
    }

    public function test_bad_input_is_refused(): void
    {
        $this->domain();
        $this->artisan('clauth:domains', ['action' => 'brand', 'host' => self::HOST, '--panel' => 'red;x'])->assertFailed();
        $this->artisan('clauth:domains', ['action' => 'brand', 'host' => 'nope.test'])->assertFailed();
    }
}
