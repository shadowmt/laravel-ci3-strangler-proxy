<?php

declare(strict_types=1);

/*
 * DB-less identity source for the Strangler-Fig PoC.
 *
 * Deliberately a hardcoded array: the point of the PoC is the auth *boundary*, not a user store,
 * and adding a database/migrations/Eloquent would obscure it. Passwords are plaintext constants,
 * which is acceptable only because nothing here is reachable beyond localhost -- a real front
 * would store password hashes and compare with password_verify(). The comparison below still uses
 * hash_equals() so the code path under review is the constant-time one.
 *
 * Key = the user_id that is vouched for by the signed X-Proxy-User-Id header, i.e. the same id the
 * legacy backend keys its own (here imaginary) user table on.
 */

return [
    'users' => [
        1 => ['user' => 'alice', 'password' => 'poc-alice', 'role' => 'admin'],
        2 => ['user' => 'bob', 'password' => 'poc-bob', 'role' => 'staff'],
    ],

    /*
     * Legacy paths (below the /legacy mount) the front requires a session for. Mirrors the backend's
     * per-screen rule -- Proxy_auth protects a screen iff its controller extends MY_Controller -- so
     * the two sides agree on which screens are public. '/legacy/' (the CI3 welcome controller, which
     * extends CI_Controller) is absent on purpose: it stays reachable with an empty cookie jar, which
     * is the hook-bypass hazard this PoC keeps visible and `make smoke` (check 3) asserts.
     *
     * This list is the front's login UX, not the trust boundary. The backend re-verifies the signature
     * on every request and answers 401 itself if a screen here is ever reached without headers, so a
     * path missing from this list cannot expose a protected legacy screen.
     */
    'protected_legacy_paths' => [
        'orders',
    ],
];
