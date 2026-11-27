<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Front-side authentication for the Strangler-Fig PoC.
 *
 * There is no user store and no guard: the identity source is config/auth_poc.php and the session
 * is the only token of authority. Everything the legacy side is later told about this visitor is
 * derived from these three session keys (LegacyProxyController signs them into X-Proxy-* headers),
 * which is why no auth model beyond "user_id + role in the session" is needed here.
 */
class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'user' => 'required|string',
            'password' => 'required|string',
        ]);

        foreach ((array) config('auth_poc.users') as $userId => $account) {
            // Both comparisons constant-time. The table is plaintext PoC data (see auth_poc.php);
            // hash_equals keeps the reviewed code path the one a real deployment would use.
            if (! hash_equals($account['user'], $credentials['user'])
                || ! hash_equals($account['password'], $credentials['password'])) {
                continue;
            }

            // Session fixation guard: a new id is minted at the privilege change, and the three
            // keys below become the sole source for every proxied request that follows.
            $request->session()->regenerate();
            $request->session()->put([
                'user_id' => (int) $userId,
                'username' => $account['user'],
                'role' => $account['role'],
            ]);

            return redirect('/dashboard');
        }

        return redirect('/login')->withErrors(['user' => 'Unknown user or password.']);
    }

    public function logout(Request $request): RedirectResponse
    {
        // Structural logout: the front session dies, so the proxy stops signing requests and the
        // legacy mount is refused by EnsureFrontSession. The backend needs no revoke endpoint and
        // gets no notification -- that is the point of the design.
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function dashboard(Request $request): View
    {
        return view('auth.dashboard', [
            'userId' => $request->session()->get('user_id'),
            'username' => $request->session()->get('username'),
            'role' => $request->session()->get('role'),
        ]);
    }
}
