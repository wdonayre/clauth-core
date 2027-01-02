<?php

namespace Tests\Feature;

use App\Services\TwoFactor;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

/** After the password or code form, the browser must be allowed to follow the redirects into a phone app. */
class ReturnToAppTest extends ClauthTestCase
{
    private function formAction(string $path = '/login'): string
    {
        preg_match('/form-action ([^;]*)/', (string) $this->keep($this->get($path))->assertOk()->headers->get('Content-Security-Policy'), $m);

        return $m[1];
    }

    public function test_sign_in_pages_may_lead_into_a_phone_app_behind_an_apps_server(): void
    {
        $this->assertSame("'self' https: http://localhost:* http://127.0.0.1:* xpenses:", $this->formAction());

        // The code page is where William's phone got stuck.
        $maria = $this->makeUser();
        $maria->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->grant($maria, $this->cbg, 'member');
        $this->authorizeCode($maria);
        $this->assertStringContainsString(' xpenses:', $this->formAction('/login/2fa'));
    }

    public function test_an_app_that_registered_its_own_link_is_allowed_during_its_sign_in_only(): void
    {
        config(['clauth.phone_app_schemes' => []]);
        $this->assertStringNotContainsString('roster:', $this->formAction());
        $this->client->forceFill(['redirect_uris' => [self::REDIRECT, 'com.foo.roster:/callback', 'javascript:alert(1)', 'http://localhost:3000/cb']])->save();
        $this->authorizeCode();
        $this->assertSame("'self' https: http://localhost:* http://127.0.0.1:* com.foo.roster:", $this->formAction());
    }

    public function test_a_used_sign_in_page_starts_again_instead_of_page_expired(): void
    {
        foreach (['/login', '/login/2fa'] as $path) {
            Route::post($path, fn () => throw new TokenMismatchException)->middleware('web')->withoutMiddleware(ValidateCsrfToken::class);
            $this->post($path)->assertRedirect(route('login'))->assertSessionHasErrors('email');
        }
        // Elsewhere nothing changes.
        Route::post('/elsewhere', fn () => throw new TokenMismatchException)->middleware('web');
        $this->post('/elsewhere')->assertStatus(419);
    }
}
