<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CSRF alternative for state-changing requests on the front's own endpoints.
 *
 * Why not a CSRF token: the classic scheme stores the token in the session and compares it on
 * submit. The backend session in this PoC is *destroyed and rebuilt on every request* (that is the
 * projection pattern), so a session-stored token -- CodeIgniter 3's own csrf_protection -- has
 * nowhere to live across a proxied form POST. Token CSRF is therefore not merely inconvenient
 * here, it is structurally unavailable on the legacy side; the front's own login/logout endpoints
 * are exempted from Laravel's token check for the same reason (bootstrap/app.php).
 *
 * What replaces it: a state-changing request is accepted only if it either
 *   - carries Origin or Referer whose host is this request's host, or
 *   - carries X-Requested-With: XMLHttpRequest (an attacker's cross-site <form> cannot set it).
 * A same-origin <form> POST passes on Origin alone: browsers send Origin on every POST, including
 * same-origin ones, so no JS is required. Only a plain cross-site form POST -- the actual CSRF
 * vector -- is refused (403).
 *
 * Host is compared, not full origin, because the PoC runs on plain http and the front host is the
 * only thing that identifies this app; a TLS deployment should tighten this to scheme+host+port.
 *
 * Partial redundancy, stated on purpose: every proxied write is additionally authenticated by the
 * X-Proxy-Signature HMAC, which a cross-site form cannot forge. This guard protects the front's own
 * endpoints (/login, /logout), which are not HMAC-signed; together the two layers cover both sides.
 */
class CrossOriginGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        if ($request->header('X-Requested-With') === 'XMLHttpRequest') {
            return $next($request);
        }

        foreach ([$request->header('Origin'), $request->header('Referer')] as $asserted) {
            if ($asserted !== null && $this->hostOf($asserted) === strtolower($request->getHost())) {
                return $next($request);
            }
        }

        return response('Cross-origin state-changing request rejected.', 403);
    }

    /**
     * Host component of an absolute URL, lowercased; null when the value is not a URL at all.
     */
    private function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return $host === null ? null : strtolower($host);
    }
}
