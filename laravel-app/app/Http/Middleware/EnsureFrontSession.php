<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Auth gate for every route that carries it (middleware alias 'front.session').
 *
 * The front owns the session, therefore it owns the authority: nothing reaches CodeIgniter at all
 * unless this request's front session carries user_id. That is what makes logout propagation
 * structural rather than something the backend has to cooperate with -- once the front session is
 * gone, the proxy never signs another request for that visitor, so the legacy app's next request
 * is refused at the front (302 /login) instead of at the backend.
 *
 * Two rules decide whether the gate applies to a given request:
 * - Legacy paths are protected iff they match config auth_poc.protected_legacy_paths, so the front
 *   agrees with the backend's rule -- a legacy screen is protected iff its controller extends
 *   MY_Controller. Keeping the CI3 welcome screen public is what preserves the P0 smoke gate, and
 *   it is not a hole: the backend still answers 401 on its own for any screen it considers protected.
 * - Any non-legacy path is gated unconditionally. The middleware is route-local -- attaching it to
 *   a front route is the route author's declaration that the screen requires a session (this is
 *   what keeps /dashboard honest; smoke check 16 pins it).
 *
 * Runs as route middleware, i.e. after the 'web' group's StartSession, so a session always exists.
 */
class EnsureFrontSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isProtectedPath($request) && $request->session()->get('user_id') === null) {
            return redirect('/login');
        }

        return $next($request);
    }

    /**
     * A non-legacy path carries the gate by declaration (see class docblock); a legacy path defers
     * to the configured prefix list.
     */
    private function isProtectedPath(Request $request): bool
    {
        $path = trim($request->path(), '/');

        if (!str_starts_with($path, 'legacy')) {
            return true;
        }

        return $this->isProtectedLegacyPath($path);
    }

    /**
     * Strip the 'legacy' mount segment, then prefix-match the remainder against the protected list.
     * 'legacy' and 'legacy/' both reduce to '' and are therefore not protected.
     */
    private function isProtectedLegacyPath(string $path): bool
    {
        $downstream = ltrim(substr($path, strlen('legacy')), '/');

        foreach ((array) config('auth_poc.protected_legacy_paths') as $prefix) {
            if ($downstream === $prefix || str_starts_with($downstream, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }
}
