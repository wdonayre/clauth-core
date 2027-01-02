<?php

namespace App\Http\Middleware;

use App\Models\OAuthClient;
use Closure;
use Illuminate\Http\Request;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $framable = $request->routeIs('admin.apps.preview');
        $response->headers->set('X-Frame-Options', $framable ? 'SAMEORIGIN' : 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        // No third-party JS anywhere; fonts from Google Fonts only.
        $response->headers->set('Content-Security-Policy', "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; script-src 'self'; form-action 'self' https: http://localhost:* http://127.0.0.1:*".$this->appSchemes($request).'; frame-ancestors '.($framable ? "'self'" : "'none'")."; base-uri 'self'");

        return $response;
    }

    /**
     * Browsers hold every redirect after a form to form-action too. Signing in on a phone ends in the app's own link
     * (xpenses://…), so without its scheme here the browser silently stays on the password or code page.
     * Two sources: apps whose server passes the sign-in on to their phone app (config), and the app being signed in to
     * when it registered such a link itself.
     */
    private function appSchemes(Request $request): string
    {
        $uris = array_map(fn ($s) => $s.'://', (array) config('clauth.phone_app_schemes'));
        if ($request->hasSession() && ($id = $request->session()->get('login.client_id'))) {
            $uris = array_merge($uris, (array) OAuthClient::find($id)?->redirect_uris);
        }
        $out = [];
        foreach ($uris as $uri) {
            if (preg_match('#^([a-z][a-z0-9+.-]*):#i', (string) $uri, $m) && ! in_array($scheme = strtolower($m[1]), ['http', 'https', 'javascript', 'data', 'blob', 'file'], true)) {
                $out[$scheme] = " $scheme:";
            }
        }

        return implode('', $out);
    }
}
