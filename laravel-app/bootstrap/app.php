<?php

use App\Http\Middleware\CrossOriginGuard;
use App\Http\Middleware\EnsureFrontSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel 12 has no app/Http/Kernel.php: aliases and the 'web' group are wired here.
        $middleware->alias([
            // Auth gate for the proxied legacy mount: 302 to /login unless the front session
            // carries user_id. Applied per-route in routes/web.php, not to the whole 'web' group,
            // because /login and the public pages must stay reachable without it.
            'front.session' => EnsureFrontSession::class,
            // CSRF alternative for state-changing requests (see the class for the rationale).
            'cross.origin' => CrossOriginGuard::class,
        ]);

        // Cookie fidelity is surgical, not a middleware blanket-exclusion (this is FIX-1).
        // The proxy routes need the 'web' group intact -- above all StartSession, without which
        // $request->session() is null on the proxy route and the auth phase cannot tell who the
        // visitor is. The only real hazard was EncryptCookies re-encrypting the legacy app's
        // Set-Cookie values, so exactly that one cookie is excluded: Laravel never decrypts an
        // incoming ci_session and never encrypts one it passes back out, so CodeIgniter's session
        // cookie survives the round trip byte-for-byte.
        $middleware->encryptCookies(except: [
            'ci_session',
        ]);

        // Proxied legacy form POSTs carry CodeIgniter's own CSRF token and never a Laravel one,
        // so everything under the proxy prefix must be exempt from Laravel's CSRF check.
        // /login and /logout are exempt for a different reason: the PoC replaces token-based CSRF
        // with CrossOriginGuard (origin/referer + X-Requested-With), because a session-stored
        // token cannot work against a backend whose session is destroyed on every request.
        // A3/A6 in the acceptance suite post to those two routes with no Laravel token present.
        $middleware->validateCsrfTokens(except: [
            'legacy',
            'legacy/*',
            'login',
            'logout',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
