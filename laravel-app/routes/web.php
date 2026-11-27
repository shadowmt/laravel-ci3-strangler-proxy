<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\LegacyProxyController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Auth vertical slice (DB-less): the front owns the session and therefore the authority.
// These are registered BEFORE the proxy mount on purpose -- Laravel matches routes in
// registration order, so a mount registered earlier would swallow /login, /logout, /dashboard.
Route::get('/login', [AuthController::class, 'showLogin']);
Route::post('/login', [AuthController::class, 'login'])->middleware('cross.origin');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('cross.origin');
Route::get('/dashboard', [AuthController::class, 'dashboard'])->middleware('front.session');

// The strangler mount stays prefix-scoped at /legacy and stays LAST.
// The broad catch-all,
//   Route::any('/{any}', [LegacyProxyController::class, 'forward'])->where('any', '.*');
// is deliberately NOT used: registered anywhere above the auth routes it would swallow them, and
// registered last it would silently make every unmatched URL a legacy 404. A production strangler
// does eventually mount the proxy last and widest; for this PoC the explicit /legacy prefix keeps
// the boundary auditable. Both forms are served directly (no redirect): public/.htaccess is
// patched at build time so the skeleton's trailing-slash 301 skips the proxy prefix, letting
// /legacy/ reach Laravel too.
//
// FIX-1: the proxy routes keep the whole 'web' group. P0 excluded EncryptCookies,
// AddQueuedCookiesToResponse, StartSession, ShareErrorsFromSession and ValidateCsrfToken from them;
// dropping StartSession also made $request->session() unavailable, so the proxy could not tell who
// was logged in and the auth gate was impossible. Cookie fidelity is now handled surgically in
// bootstrap/app.php with encryptCookies(except: ['ci_session']), which is what actually protected
// CodeIgniter's cookie, and StartSession/ShareErrorsFromSession/queued cookies now run here as
// they do everywhere else (the front's own laravel_session rides alongside the legacy ci_session).
//
// ValidateCsrfToken is the one middleware still removed per-route. It is redundant with the
// validateCsrfTokens(except: ['legacy','legacy/*']) exemption, but it is kept as a second,
// route-local guarantee that an upstream legacy form POST -- which carries CodeIgniter's own token
// and never a Laravel one -- can never be answered by Laravel with a 419 before it reaches the
// backend. That fidelity matters only for POST/PUT, i.e. exactly the verbs this route forwards.
const PROXY_WEB_MIDDLEWARE_EXCLUDED = [
    ValidateCsrfToken::class,
];

Route::any('/legacy', [LegacyProxyController::class, 'forward'])
    ->middleware('front.session')
    ->withoutMiddleware(PROXY_WEB_MIDDLEWARE_EXCLUDED);
Route::any('/legacy/{any}', [LegacyProxyController::class, 'forward'])
    ->where('any', '.*')
    ->middleware('front.session')
    ->withoutMiddleware(PROXY_WEB_MIDDLEWARE_EXCLUDED);
