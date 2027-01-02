<?php

namespace App\Http\Controllers\Auth;

use App\Models\Application;
use App\Models\Connection;
use App\Services\Connections;
use App\Services\Domains;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Continue with <connection>" for OIDC, OAuth 2 and Facebook connections (SPEC-platform §7). Same shape as Google:
 * the callback is always on the main domain (/login/c/{key}/callback); a sign-in started on an app's own domain hops
 * to main and comes back through SSO. Authorization code flow with state, PKCE (OIDC/OAuth) and nonce (OIDC).
 * The ID token comes straight from the provider's token endpoint over TLS, so it is checked for issuer, audience,
 * expiry and nonce (OIDC Core §3.1.3.7) rather than by signature.
 */
class ConnectionLoginController
{
    use Federated;

    private static function metaUrl(string $host, string $path): string
    {
        return "https://$host.facebook.com/".config('services.facebook.version')."/$path";
    }

    private function connection(string $key): Connection
    {
        $c = Connection::with('organization')->where('key', $key)->first();
        abort_unless($c && $c->isSignIn() && $c->isActive() && ! $c->organization?->isSuspended(), 404);

        return $c;
    }

    public function redirect(Request $request, string $key)
    {
        $c = $this->connection($key);
        [$invite, $inviteToken] = $this->inviteForFlow($request);
        $flowApp = $invite ? $invite->primaryApp() : $this->flowApp($request);
        if (! \App\Services\SigninPolicies::allowsVia($flowApp, $c->key)) {
            return redirect()->route('login')->withErrors(['email' => 'This app doesn’t use that way to sign in.']);
        }
        if ($domain = $request->attributes->get('clauth.domain')) {
            return redirect()->away(Domains::mainUrl("login/c/$key?".http_build_query(array_filter([
                'back' => $domain->host, 'app' => $flowApp?->key, 'remember' => $request->boolean('remember') ? 1 : null,
                'login_hint' => $request->query('login_hint'), 'invite' => $inviteToken,
            ]))));
        }
        $back = strtolower((string) $request->query('back'));
        $backDomain = $back ? Domains::activeFor($back) : null;
        $request->session()->put('login.remember', $request->boolean('remember') || $request->session()->get('login.remember', false));
        if (($appKey = (string) $request->query('app')) && ! $request->session()->has('login.client_id')) {
            $app = Application::where('key', $appKey)->first();
            if ($app && (! $backDomain || $backDomain->serves($app))) {
                $request->session()->put('login.app_key', $app->key);
            }
        }
        $this->stashSignupApp($request, $backDomain);
        $this->stashInvite($request, $invite, $inviteToken);
        $state = Str::random(40);
        $verifier = Str::random(64);
        $nonce = Str::random(32);
        $request->session()->put("fed.$state", ['key' => $c->key, 'verifier' => $verifier, 'nonce' => $nonce, 'back' => $backDomain?->host, 'at' => time()]);
        $params = ['client_id' => $c->cfg('client_id'), 'redirect_uri' => $this->callbackUrl($c), 'response_type' => 'code', 'state' => $state];

        try {
            if ($c->type === 'meta') {
                return redirect()->away(self::metaUrl('www', 'dialog/oauth').'?'.http_build_query($params + ['scope' => 'email,public_profile']));
            }
            if ($c->type === 'apple') {
                // Apple: asking for name/email requires form_post (it POSTs back; see the session-less POST route).
                return redirect()->away($this->discovery($c)['authorization_endpoint'].'?'.http_build_query($params + ['scope' => 'name email', 'response_mode' => 'form_post', 'nonce' => $nonce]));
            }
            $params += ['code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'];
            if ($c->type === 'oidc') {
                $params += ['scope' => $c->cfg('scopes') ?: 'openid email profile', 'nonce' => $nonce, 'prompt' => 'select_account']
                    + array_filter(['login_hint' => $request->query('login_hint')]);

                return redirect()->away($this->discovery($c)['authorization_endpoint'].'?'.http_build_query($params));
            }

            return redirect()->away($c->cfg('authorize_url').(str_contains($c->cfg('authorize_url'), '?') ? '&' : '?').http_build_query($params + array_filter(['scope' => $c->cfg('scopes')])));
        } catch (Throwable $e) {
            report($e);

            return $this->federatedFail($backDomain?->host, 'failed');
        }
    }

    /** My account › Link: sign in with the provider once to attach it to the signed-in account (main domain). */
    public function link(Request $request, string $key)
    {
        $c = $this->connection($key);
        if (! Domains::isMain($request->getHost()) && ! in_array(strtolower($request->getHost()), Domains::mainAliases(), true)) {
            return redirect()->away(Domains::mainUrl("account/link/c/$key"));
        }
        abort_if($c->organization_id && ! $request->user()->organizations()->where('organizations.id', $c->organization_id)->exists(), 404);
        $state = Str::random(40);
        $verifier = Str::random(64);
        $nonce = Str::random(32);
        $request->session()->put("fed.$state", ['key' => $c->key, 'verifier' => $verifier, 'nonce' => $nonce, 'back' => null, 'at' => time(), 'link' => $request->user()->id]);
        $params = ['client_id' => $c->cfg('client_id'), 'redirect_uri' => $this->callbackUrl($c), 'response_type' => 'code', 'state' => $state];
        try {
            if ($c->type === 'meta') {
                return redirect()->away(self::metaUrl('www', 'dialog/oauth').'?'.http_build_query($params + ['scope' => 'email,public_profile']));
            }
            $params += ['code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'];
            if ($c->type === 'oidc') {
                return redirect()->away($this->discovery($c)['authorization_endpoint'].'?'.http_build_query($params + ['scope' => $c->cfg('scopes') ?: 'openid email profile', 'nonce' => $nonce, 'prompt' => 'select_account']));
            }

            return redirect()->away($c->cfg('authorize_url').(str_contains($c->cfg('authorize_url'), '?') ? '&' : '?').http_build_query($params + array_filter(['scope' => $c->cfg('scopes')])));
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('account')->withErrors(['social' => "Couldn’t reach {$c->name}. Try again later."]);
        }
    }

    public function unlink(Request $request, string $key)
    {
        $identity = $request->user()->socialIdentities()->where('provider', $key)->firstOrFail();
        $identity->delete();
        \App\Services\Audit::log('security.social_unlinked', 'security', $request->user(), before: ['provider' => $key, 'email' => $identity->email], actorType: 'user');

        return back()->with('status', 'Unlinked. Sign in another way from now on.');
    }

    public function callback(Request $request, string $key)
    {
        abort_unless(Domains::isMain($request->getHost()) || in_array(strtolower($request->getHost()), Domains::mainAliases(), true), 404);
        $c = $this->connection($key);
        $flow = $request->session()->pull('fed.'.$request->query('state'));
        if (! $flow || $flow['key'] !== $c->key || time() - $flow['at'] > 900) {
            return $this->federatedFail(null, 'failed');
        }
        $back = $flow['back'];
        if ($request->has('error') || ! $request->filled('code')) {
            return $this->federatedFail($back, 'cancelled');
        }
        try {
            [$id, $email, $verified, $name] = match ($c->type) {
                'oidc' => $this->oidc($c, (string) $request->query('code'), $flow),
                'oauth' => $this->oauth($c, (string) $request->query('code'), $flow),
                'meta' => $this->meta($c, (string) $request->query('code')),
                'apple' => $this->apple($c, (string) $request->query('code'), $flow, (string) $request->query('user')),
            };
        } catch (Throwable $e) {
            report($e);

            return $this->federatedFail($back, 'failed');
        }
        if ($id === '') {
            return $this->federatedFail($back, 'failed');
        }
        if ($linkFor = $flow['link'] ?? null) {
            $user = $request->user();
            if (! $user || $user->id !== $linkFor) {
                return redirect()->route('login');
            }
            $taken = \App\Models\SocialIdentity::where('provider', $c->key)->where('provider_id', $id)->where('user_id', '!=', $user->id)->exists();
            if ($taken) {
                return redirect()->route('account')->withErrors(['social' => "That {$c->name} account is already linked to another Clauth account."]);
            }
            if (Connections::emailMismatch($c->key, $c, $email, $user->email)) {
                return redirect()->route('account')->withErrors(['social' => "That {$c->name} account’s email doesn’t match this account. Use the {$c->name} account for {$user->email}."]);
            }
            $user->socialIdentities()->updateOrCreate(['provider' => $c->key], ['provider_id' => $id, 'email' => $email]);
            \App\Services\Audit::log('security.social_linked', 'security', $user, after: ['provider' => $c->key, 'email' => $email], actorType: 'user');

            return redirect()->route('account')->with('status', "{$c->name} linked. You can now use “Continue with {$c->name}”.");
        }

        return $this->federatedFinish($request, $c->key, $id, $email, $verified, $c, $name, $back);
    }

    /** @return array{0:string,1:?string,2:bool,3:?string} [id, email, email verified, name] */
    private function oidc(Connection $c, string $code, array $flow): array
    {
        $d = $this->discovery($c);
        $tok = Http::asForm()->acceptJson()->timeout(15)->post($d['token_endpoint'], [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->callbackUrl($c),
            'client_id' => $c->cfg('client_id'), 'client_secret' => $c->cfg('client_secret'), 'code_verifier' => $flow['verifier'],
        ])->throw()->json();
        $claims = $this->jwtClaims((string) ($tok['id_token'] ?? ''));
        $iss = rtrim((string) ($claims['iss'] ?? ''), '/');
        $aud = (array) ($claims['aud'] ?? []);
        $expected = rtrim($d['issuer'] ?? $c->cfg('issuer'), '/');
        // Microsoft's "common"/"organizations" issuers put the tenant id in the token's iss.
        $issOk = $iss === $expected || (str_contains($expected, '{tenantid}') && preg_match('#^'.str_replace('\{tenantid\}', '[0-9a-f-]{36}', preg_quote($expected, '#')).'$#', $iss));
        if (! $issOk || ! in_array($c->cfg('client_id'), $aud, true) || ($claims['exp'] ?? 0) < time() - 60 || ($claims['nonce'] ?? null) !== $flow['nonce']) {
            throw new \RuntimeException("ID token from {$c->key} failed checks (iss/aud/exp/nonce).");
        }
        if (empty($claims['email']) && ! empty($d['userinfo_endpoint']) && ! empty($tok['access_token'])) {
            $claims += Http::withToken($tok['access_token'])->acceptJson()->timeout(15)->get($d['userinfo_endpoint'])->throw()->json() ?? [];
        }
        $email = $claims['email'] ?? $claims['preferred_username'] ?? null;
        $email = is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;

        return [(string) ($claims['sub'] ?? ''), $email, filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN), $claims['name'] ?? null];
    }

    /** Sign in with Apple: the client secret is a short-lived ES256 JWT; the name comes only on the first sign-in (`user`). */
    private function apple(Connection $c, string $code, array $flow, string $user): array
    {
        $d = $this->discovery($c);
        $tok = Http::asForm()->acceptJson()->timeout(15)->post($d['token_endpoint'], [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->callbackUrl($c),
            'client_id' => $c->cfg('client_id'), 'client_secret' => self::appleSecret($c),
        ])->throw()->json();
        $claims = $this->jwtClaims((string) ($tok['id_token'] ?? ''));
        if (rtrim((string) ($claims['iss'] ?? ''), '/') !== Connections::APPLE_ISSUER || ! in_array($c->cfg('client_id'), (array) ($claims['aud'] ?? []), true)
            || ($claims['exp'] ?? 0) < time() - 60 || ($claims['nonce'] ?? null) !== $flow['nonce']) {
            throw new \RuntimeException("ID token from {$c->key} failed checks (iss/aud/exp/nonce).");
        }
        $n = json_decode($user, true)['name'] ?? null;
        $name = is_array($n) ? trim(($n['firstName'] ?? '').' '.($n['lastName'] ?? '')) : null;
        $email = isset($claims['email']) && filter_var($claims['email'], FILTER_VALIDATE_EMAIL) ? $claims['email'] : null;

        return [(string) ($claims['sub'] ?? ''), $email, filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN), $name ?: null];
    }

    /** Apple's client secret: a JWT signed with the connection's .p8 key (Team ID as issuer, Services ID as subject). */
    public static function appleSecret(Connection $c): string
    {
        $key = \Lcobucci\JWT\Signer\Key\InMemory::plainText((string) $c->cfg('private_key'));
        $cfg = \Lcobucci\JWT\Configuration::forAsymmetricSigner(new \Lcobucci\JWT\Signer\Ecdsa\Sha256, $key, $key);
        $now = new \DateTimeImmutable('@'.time());

        return $cfg->builder()->issuedBy((string) $c->cfg('team_id'))->issuedAt($now)->expiresAt($now->modify('+5 minutes'))
            ->permittedFor(Connections::APPLE_ISSUER)->relatedTo((string) $c->cfg('client_id'))->withHeader('kid', (string) $c->cfg('key_id'))
            ->getToken($cfg->signer(), $cfg->signingKey())->toString();
    }

    private function oauth(Connection $c, string $code, array $flow): array
    {
        $tok = Http::asForm()->acceptJson()->timeout(15)->post($c->cfg('token_url'), [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->callbackUrl($c),
            'client_id' => $c->cfg('client_id'), 'client_secret' => $c->cfg('client_secret'), 'code_verifier' => $flow['verifier'],
        ])->throw()->json();
        $u = Http::withToken((string) ($tok['access_token'] ?? ''))->acceptJson()->timeout(15)->get($c->cfg('userinfo_url'))->throw()->json() ?? [];
        $email = data_get($u, $c->cfg('email_field') ?: 'email');

        return [(string) data_get($u, $c->cfg('id_field') ?: 'id', ''), is_string($email) ? $email : null,
            filter_var(data_get($u, 'email_verified', data_get($u, 'verified_email', false)), FILTER_VALIDATE_BOOLEAN), data_get($u, $c->cfg('name_field') ?: 'name')];
    }

    private function meta(Connection $c, string $code): array
    {
        $tok = Http::acceptJson()->timeout(15)->get(self::metaUrl('graph', 'oauth/access_token'), ['client_id' => $c->cfg('client_id'), 'client_secret' => $c->cfg('client_secret'),
            'redirect_uri' => $this->callbackUrl($c), 'code' => $code])->throw()->json();
        $access = (string) ($tok['access_token'] ?? '');
        $u = Http::acceptJson()->timeout(15)->get(self::metaUrl('graph', 'me'), ['fields' => 'id,name,email', 'access_token' => $access,
            'appsecret_proof' => hash_hmac('sha256', $access, (string) $c->cfg('client_secret'))])->throw()->json() ?? [];

        // Facebook doesn't say whether an email was confirmed: never link by email unless the connection trusts it.
        return [(string) ($u['id'] ?? ''), $u['email'] ?? null, (bool) $c->cfg('trust_email', false), $u['name'] ?? null];
    }

    /**
     * Facebook's "data deletion request" callback: someone removed Clauth in their Facebook settings and asked for their
     * data to be deleted. What Clauth has from Facebook is the link (their Facebook ID and email there), so that goes;
     * the Clauth account stays and is deleted from the data deletion page. Answers with a page that shows it's done.
     */
    public function dataDeletion(Request $request, string $key)
    {
        $c = Connection::where('key', $key)->where('type', 'meta')->firstOrFail();
        [$sig, $payload] = array_pad(explode('.', (string) $request->input('signed_request'), 2), 2, '');
        $b64 = fn (string $v) => (string) base64_decode(strtr($v, '-_', '+/'));
        $data = json_decode($b64($payload), true);
        abort_unless($payload !== '' && hash_equals(hash_hmac('sha256', $payload, (string) $c->cfg('client_secret'), true), $b64($sig))
            && is_array($data) && filled($data['user_id'] ?? null), 400, 'Bad signed_request.');
        $identity = \App\Models\SocialIdentity::where('provider', $c->key)->where('provider_id', (string) $data['user_id'])->first();
        $user = $identity?->user;
        $identity?->delete();
        $ref = Str::lower(Str::random(20));
        \App\Services\Audit::log('security.social_data_deleted', 'security', $user, after: ['provider' => $c->key, 'ref' => $ref, 'found' => (bool) $identity], actorType: 'system');

        return response()->json(['url' => Domains::mainUrl("data-deletion?ref=$ref"), 'confirmation_code' => $ref]);
    }

    private function discovery(Connection $c): array
    {
        $issuer = $c->type === 'apple' ? Connections::APPLE_ISSUER : (string) $c->cfg('issuer');

        return Cache::remember('oidc-discovery:'.$c->id.':'.md5($issuer), 3600, function () use ($issuer) {
            $d = Http::acceptJson()->timeout(10)->get(rtrim($issuer, '/').'/.well-known/openid-configuration')->throw()->json();
            if (empty($d['authorization_endpoint']) || empty($d['token_endpoint'])) {
                throw new \RuntimeException("{$issuer} has no usable discovery document.");
            }

            return $d;
        });
    }

    private function jwtClaims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \RuntimeException('No ID token.');
        }

        return json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) ?: throw new \RuntimeException('Bad ID token.');
    }

    private function callbackUrl(Connection $c): string
    {
        return Domains::mainUrl("login/c/{$c->key}/callback");
    }
}
