<?php

namespace App\Providers;

use App\Http\Controllers\BarScriptController;
use App\Models\OAuthClient;
use App\OAuth\ClauthAccessToken;
use App\OAuth\IdTokenResponse;
use App\OAuth\TokenContext;
use App\Services\Settings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend('translation.loader', fn ($loader) => new \App\Translation\OverrideLoader($loader));
        Passport::ignoreRoutes();
        $this->app->scoped(TokenContext::class);
    }

    public function boot(): void
    {
        \App\Models\Grant::observe(\App\Observers\GrantObserver::class);
        \App\Models\User::observe(\App\Observers\UserObserver::class);
        // CLBrain connector (config/clbrain.php): membership and organization changes for mapped organizations' brains.
        \App\Models\OrganizationMember::observe(\App\Observers\OrganizationMemberObserver::class);
        \App\Models\Organization::observe(\App\Observers\OrganizationObserver::class);
        // clbrain/laravel 0.3.0 setup call: organizations for the CLBrain Platform tab's picker (id = slug).
        \CLBrain\Laravel\Brain::accountsUsing(fn () => \App\Services\BrainFeed::accounts());
        if (str_starts_with(config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Passport::useClientModel(OAuthClient::class);
        Passport::useAccessTokenEntity(ClauthAccessToken::class);
        Passport::$authorizationServerResponseType = new IdTokenResponse;
        Passport::tokensExpireIn(now()->addMinutes(config('clauth.access_token_minutes')));
        Passport::refreshTokensExpireIn(now()->addDays(config('clauth.refresh_token_days')));
        Passport::tokensCan(config('clauth.scopes'));
        Passport::$revokeRefreshTokenAfterUse = true;

        RateLimiter::for('login', fn (Request $r) => Limit::perMinute(5)->by(mb_strtolower((string) $r->input('email')).'|'.$r->ip()));
        RateLimiter::for('mfa', fn (Request $r) => Limit::perMinute(10)->by(($r->session()->get('login.user_id') ?? '').'|'.$r->ip()));
        // Token requests per client per minute: 30 by default, the publisher's limit for outside organizations (§10.1),
        // more for William's own organizations' apps.
        RateLimiter::for('token', function (Request $r) {
            $clientId = (string) ($r->input('client_id') ?: $r->getUser() ?: '');
            $per = Cache::remember('clauth.token_limit.'.$clientId, 60, function () use ($clientId) {
                $org = $clientId ? OAuthClient::with('app.publisher')->find($clientId)?->app?->publisher : null;

                return $org ? ($org->limit('token_per_minute') ?? 120) : 30;
            });

            return Limit::perMinute($per)->by($clientId.'|'.$r->ip());
        });
        RateLimiter::for('forgot', fn (Request $r) => Limit::perMinute(3)->by($r->ip()));

        // The Clauth bar script. Registered here (not in routes/web.php) so it carries no session or cookies.
        // No .js ending on purpose: the web server caches *.js forever, and bar updates must reach apps within minutes.
        Route::get('/bar/v1', BarScriptController::class)->name('bar.v1');
        // Sign in with Apple posts back (form_post). This route has no session on purpose: a cross-site POST carries no
        // session cookie, and starting one would replace the visitor's. It hands the answer to the normal GET callback.
        Route::post('/login/c/{key}/callback', fn (\Illuminate\Http\Request $r, string $key) => redirect()->to(
            \App\Services\Domains::mainUrl("login/c/$key/callback").'?'.http_build_query(array_filter($r->only(['code', 'state', 'error', 'user']))), 303
        ))->where('key', '[a-z0-9-]{1,40}')->middleware('throttle:30,1')->name('login.connection.callback.post');
        // Branded accounts: an organization's public logo (no session), and every sign-in page and email knows its brand.
        Route::get('/brand/{org}/logo', [\App\Http\Controllers\BrandController::class, 'logo'])->name('brand.logo');
        \Illuminate\Support\Facades\View::composer(['layouts.auth', 'layouts.portal', 'auth.*', 'mail.*', 'pages.*', 'account.*'], function ($view) {
            if (! array_key_exists('brand', $view->getData())) {
                $app = $view->getData()['app'] ?? null;
                $view->with('brand', \App\Services\Brand::current($app instanceof \App\Models\Application ? $app : null));
            }
        });

        config(['session.lifetime' => (int) (rescue(fn () => Settings::get('session_idle_hours'), 8, false) * 60)]);
    }
}
