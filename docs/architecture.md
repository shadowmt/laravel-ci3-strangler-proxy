# Architecture deep dive — Laravel 12 front, CodeIgniter 3.1.13 behind

The engineering companion to the [README](../README.en.md). Every "observed:" block is a command I
executed against the live container stack while writing this, pasted verbatim; session tokens are
masked (`<redacted>`). The PoC code is not frozen: the gate defect found while writing this was
fixed and pinned by smoke check 16 (last section); everything still listed as a defect below is
described and reported, not patched. Conventions: `podman exec laravel-front ...` /
`podman exec legacy-ci3 ...` run inside the containers, `curl` on the host against the front's
published port `http://localhost:${FRONT_HTTP_PORT:-8000}` (default `8000`); there is no `docker` binary and host PHP/composer are never used.

## The stack as built

| piece | image | port | network | role |
|---|---|---|---|---|
| `laravel-front` | `poc/laravel-front:p0` (`php:8.4-apache`) | `127.0.0.1:${FRONT_HTTP_PORT:-8000}->80/tcp` (loopback-only; var, default 8000) | `edge` + `ci3-internal` | login, session, auth gate, header sanitisation, HMAC signing |
| `legacy-ci3` | `poc/legacy-ci3:p0` (`php:8.1-apache`) | none published | `ci3-internal` (`internal: true`) | CodeIgniter 3.1.13, verifies signatures, projects them onto its session API |

```text
$ podman ps --format '{{.Names}} {{.Ports}}' | grep -E 'laravel-front|legacy-ci3'
legacy-ci3 80/tcp
laravel-front 127.0.0.1:8000->80/tcp
```

`legacy-ci3` has **no `ports:` key at all** (`compose.yaml:41`) and `ci3-internal` is
`internal: true` (`compose.yaml:56-57`). The backend is unreachable from the host even by
container IP — verified:

```text
$ ip=$(podman inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' legacy-ci3)
$ curl -sS -o /dev/null --max-time 3 -w "curl http://$ip -> %{http_code}\n" "http://$ip/"
curl: (28) Connection timed out after 3002 milliseconds
curl http://10.89.5.2 -> 000
```

So the only writer of the headers the backend trusts (`X-Proxy-*`, `X-Forwarded-Host`) is the
front — a property §2 leans on heavily.

Vendoring is build-time and inside the images (this repo lives on a Windows drive, where bind
mounts give Apache wrong ownership): Laravel 12 via a stage-1
`composer create-project laravel/laravel /app "^12.0"`; CodeIgniter 3.1.13 via
`ADD https://github.com/bcit-ci/CodeIgniter/archive/refs/tags/3.1.13.tar.gz` + explicit `tar -xzf`
(podman/buildah `ADD <url>` does **not** auto-extract); PHP 8.1 for CI3 because 3.x declares no
8.2+ support. The backend receives `PROXY_SHARED_SECRET` / `PROXY_SYNC_MODE` via Apache `PassEnv`
baked in its Dockerfile — mod_php does not inherit the container environment on its own.

## 1. Logout propagation — 4 candidate mechanisms compared

The requirement: after logout at the front, every `/legacy` screen must stop serving that visitor —
even though the legacy app historically trusts its own `ci_session` cookie. Four mechanisms:

| # | mechanism | where enforcement lives | added cost | failure mode | verdict |
|---|---|---|---|---|---|
| a | **stateless projection** (backend holds no revocable session) | the front's signing decision | none beyond the pattern itself | none specific to logout | **IMPLEMENTED** |
| b | front emits `Set-Cookie` expiring `ci_session` | the browser's cookie jar | one header on logout | browser-side only; a copied value stays live inside the TTL | design fallback for session mode; not implemented |
| c | server-to-server **revoke endpoint** on the backend | the backend session store | new endpoint, idempotency, ordering, retries, cross-clock session identity | best-effort; inverts the trust direction | **REJECTED** |
| d | rely on the **backend session TTL** | backend session GC | nothing | window in which a stolen cookie authenticates; in stateless mode there is no server-side session to expire | **REJECTED** |

```mermaid
flowchart TD
    A["visitor submits logout at the front"] --> B["AuthController logout invalidates the Laravel session"]
    B --> C["the proxy now has no user_id to assert - signing is impossible"]
    C --> D["visitor requests /legacy/orders again"]
    D --> E{"front.session gate"}
    E -->|"session gone"| G["302 to /login - the backend is never contacted"]
    E -->|"signed request"| H["only possible while a front session exists"]
    G --> I["nothing to revoke server-side: the backend never held authoritative state"]
```

### a. Stateless projection — implemented

The backend's session is destroyed and rebuilt from the verified `X-Proxy-*` headers on **every**
request (`legacy-ci3-app/libraries/Proxy_auth.php`, wired as a `post_controller_constructor` hook
in `legacy-ci3-app/config/hooks.php`). It therefore holds nothing that could outlive the front
session. Logout (`AuthController::logout` → `session()->invalidate()`) removes the input to the
signature, so `EnsureFrontSession` bounces the next `/legacy` request before a byte reaches the
backend — no endpoint, no cross-service call, no coordination. Propagation is a property of the
architecture, which is exactly why it cannot drift or fail delivery. Observed live:

```text
$ curl -sS -b $JAR -o /dev/null -w 'before logout: GET /legacy/orders code=%{http_code}\n' http://localhost:8000/legacy/orders
before logout: GET /legacy/orders code=200
$ curl -sS -b $JAR -c $JAR -o /dev/null -w 'logout: POST /logout code=%{http_code} redirect=%{redirect_url}\n' -X POST http://localhost:8000/logout -H 'Origin: http://localhost:8000' -H 'X-Requested-With: XMLHttpRequest'
logout: POST /logout code=302 redirect=http://localhost:8000/login
$ curl -sS -b $JAR -o /dev/null -w 'after logout: GET /legacy/orders code=%{http_code} redirect=%{redirect_url}\n' http://localhost:8000/legacy/orders
after logout: GET /legacy/orders code=302 redirect=http://localhost:8000/login
```

which is also `smoke` check 11:
`PASS [11] logout 302 and protected screen 302 again observed=logout=302 after=302`

### b. `Set-Cookie` expiring `ci_session` — the fallback *for session mode*, not implemented

If the deployment ran `PROXY_SYNC_MODE=session` (the contrast mode), the backend's `ci_session`
would again be a real stored session, and the cheap mitigation would be to answer logout with
`Set-Cookie: ci_session=; Max-Age=0` so the browser forgets it. Not implemented, because it is
strictly weaker than (a): it affects only **this browser** — a value already copied out of devtools
stays replayable until TTL — and non-browser clients ignore `Set-Cookie` entirely. The TTL such a
fallback would wait out is visible in `smoke` check 14: `Max-Age=7200`, a two-hour live wire for a
copied cookie. Session mode exists only to make (a)'s cost/benefit visible, so a mitigation for
the mode nobody should run would be dead code.

### c. A server-to-server revoke endpoint — rejected

The intuitive answer, and the wrong one. It **inverts the trust direction**: the legacy app becomes
a dependency of the front's logout path — logout blocks on (or best-efforts toward) the very
component being strangled. It drags in idempotency (double/retried logout), ordering (a revoke
arriving before the login that minted the session), retries (backend down at logout time — when it
recovers, is the session dead or not?), and a shared notion of session identity across two services
and two clocks (the front never sees the backend mint its id until the response comes back). Every
fix still lands at "best-effort": a dropped revoke leaves an authenticated session alive. (a) gets
the same outcome structurally, with no moving parts.

### d. Rely on the backend session TTL — rejected

The observed `ci_session` cookie carries `Max-Age=7200` (stateless response in §2; `smoke` check
14). TTL-only expiry means every logout leaves a stolen-or-copied cookie authenticating for up to
two hours. And in stateless mode — the implemented default — there is **no server-side session to
expire at all**, so (d) is not even expressible; TTL only protects state that (a) refuses to keep.

## 2. Side effects of the projection pattern

Honest costs, no marketing:

**1. Any backend-side state that should survive a request is gone.** `sync()` drops the incoming
cookie before the session library starts (`Proxy_auth.php:105-108`) and `MY_Controller::__construct`
deliberately never loads the session, so every request opens a brand-new PHP session. CI3 flashdata,
server-side counters, CSRF state, wizard steps, per-session caches — none persist across two proxied
requests; screens that lean on them must move their state elsewhere. The backend even tells you it
ignored your cookie when you faithfully sent one:

```text
$ podman exec laravel-front php /var/www/html/tests/sign_probe.php rawcookie | grep -E 'sentinel_sent=|ci_session_received='
sentinel_sent=ci_session=0neSentin3lCookieValu3ForFidelity
ci_session_received=0neSentin3lCookieValu3ForFidelity
ci_session_received=0neSentin3lCookieValu3ForFidelity
```

The sentinel echoes back (cookie fidelity — Laravel passes it through untouched, both legs) but the
screen was rebuilt without consulting it.

**2. `ci_session` rotates on every request and carries zero authority — and that is the point.**
In stateless mode the backend still emits a fresh `Set-Cookie: ci_session=...` per proxied response
(PHP opened a new session), so the value never repeats:

```text
$ curl -sS -b $JAR -D - -o /dev/null http://localhost:8000/legacy/orders | grep -i '^set-cookie: ci_session' | sha256sum
230384066e3cdbf2ff13fa02bbf1165d0648aee688ef7a6339218e968f0d07fa  -
$ curl -sS -b $JAR -D - -o /dev/null http://localhost:8000/legacy/orders | grep -i '^set-cookie: ci_session' | sha256sum
8616a9dd5705381f6b8366fe07494db9fd8c62c671030b0fd9235a0d28071f8a  -
$ curl -sS -b $JAR http://localhost:8000/legacy/orders | grep 'ci_session_received'
ci_session_received=(none)
```

(hashes of the raw header line; values unshown.) A rotating, authority-less cookie is exactly what
makes §1a structural: a stolen `ci_session` buys nothing, so there is nothing to revoke. The trade:
any developer who later treats `ci_session` as a credential reintroduces the problem — this must be
a known invariant on the legacy side, documented here, not folklore.

**3. Every proxied request pays the full bill:** four header parses, one
`hash_hmac('sha256', ...)`, one `hash_equals`, then `load->library('session')` starting a new
files-backed session (a write to `/var/www/html/application/cache` per request). Throughput impact
was not measured (`not verified`); the claim is only that this work happens per request and never
scales down, because there is no cached trust state to reuse.

**4. Clock skew is a correctness dependency.** The window is `MAX_PAST = 60` / `MAX_FUTURE = 5`
(`Proxy_auth.php:40-41`): a signature minted by a front clock more than 5s ahead of the backend's
fails as firmly as a 120-second replay succeeds in — and a captured request replays for up to 60s:

```text
$ podman exec laravel-front php /var/www/html/tests/sign_probe.php replay | grep -E '^(status=|legacy)'
status=403
legacy backend refused the request: timestamp is older than 60s or newer than 5s relative to this container's clock
```

**5. The shared secret is the entire trust boundary.** Anyone inside `ci3-internal` holding
`PROXY_SHARED_SECRET` mints any identity for any path (60s per mint). The network is part of the
control: the backend publishes no port (check 4) and has no route from the host (timeout probe in
"The stack as built"). Defend that invariant forever, in every environment; a real deployment
should also rotate the secret and pin source identity at the network layer.

**6. The hook-bypass hazard, kept visible.** `sync()` decides whether a request needs the front's
assertion by one line — `is_subclass_of($CI, ...'Controller')` (`Proxy_auth.php:88`) — so protection
is opt-in per controller. The stock `Welcome` (`legacy-ci3-app/controllers/Welcome.php`) extends
`CI_Controller` and is deliberately reachable with an empty cookie jar; `smoke` check 3 asserts it:

```text
$ curl -sS -o /dev/null -w 'GET /legacy/ code=%{http_code}\n' http://localhost:8000/legacy/
GET /legacy/ code=200
$ curl -sS http://localhost:8000/legacy/ | grep -c 'Welcome to CodeIgniter'
2
```

The difference between `Welcome` and `Orders` is a base class in a source file — **invisible from
the outside**: both answer normally-shaped HTML through the same mount, and no HTTP response says
"this screen forgot to require the signature". In a real migration every moved screen must be
re-parented under `MY_Controller`, and each missed one is an unauthenticated hole. The PoC keeps
the gap asserted rather than pretending it does not exist.

## 3. CSRF without a session-stored token

**Why CI3's own CSRF cannot work.** CodeIgniter 3's `csrf_protection` stores the token in the CI3
session and compares it on submit. That session is destroyed and rebuilt before every controller
method runs (§2), so a token has nowhere to live between form render and submit — token CSRF is
structurally unavailable on the legacy side, not merely inconvenient. The shipped config agrees:

```text
$ podman exec legacy-ci3 grep -n csrf_protection /var/www/html/application/config/config.php
460:$config['csrf_protection'] = FALSE;
```

**What the front implements instead.** `laravel-app/app/Http/Middleware/CrossOriginGuard.php`
(guarding `POST /login`/`POST /logout` via the `cross.origin` alias) enforces three substitutes:

1. **State-changing methods only** — `GET`/`HEAD`/`OPTIONS` pass through (`:39-41`); reads cannot be
   CSRF and pay nothing.
2. **`X-Requested-With: XMLHttpRequest` alone is accepted** (`:43-45`) — a cross-site `<form>` cannot
   set custom headers, so same-app XHR callers satisfy the guard cheaply.
3. **Same-origin `Origin`/`Referer`** (`:47-51`) — host compared to the request host; everything else
   gets 403. A plain same-origin `<form>` POST passes on `Origin` (browsers send it even
   same-origin), so the dashboard's no-JS logout button works.

```text
$ curl -sS -o /dev/null -w 'POST /logout (no headers) code=%{http_code}\n' -X POST http://localhost:8000/logout
POST /logout (no headers) code=403
$ curl -sS -X POST http://localhost:8000/logout | head -1
Cross-origin state-changing request rejected.
$ curl -sS -o /dev/null -w 'POST /logout (Origin only) code=%{http_code}\n' -X POST http://localhost:8000/logout -H 'Origin: http://localhost:8000'
POST /logout (Origin only) code=302
```

**Laravel's own token middleware is removed exactly where it would misfire.**
`bootstrap/app.php:43-48` exempts `legacy`, `legacy/*`, `login`, `logout` from `ValidateCsrfToken` —
proxied legacy form POSTs carry CI3's token (or none) and would die with a Laravel 419 before
reaching the backend — and `routes/web.php:43-49` repeats the removal route-locally on the proxy
routes as a second guarantee.

**The key argument.** For the proxied side the `X-Proxy-Signature` HMAC already subsumes most of
what a CSRF token was buying: a cross-site form can carry the victim's cookies but cannot carry a
valid `X-Proxy-*` set, because the attacker's page cannot read `PROXY_SHARED_SECRET` (the
same-origin policy constrains the attacker too) and cannot compute the HMAC. The backend demands
those headers regardless of cookies, so ambient-credential forgery dies at the backend itself —
the `noheaders=401` half of `smoke` check 12, observed:

```text
$ podman exec laravel-front php /var/www/html/tests/sign_probe.php noheaders | grep -E '^(status=|legacy)'
status=401
legacy backend refused the request: missing user_id assertion header
```

**What it does NOT cover — precisely.** CrossOriginGuard protects the front's own two endpoints with
weaker guarantees than a token. A same-origin request *is itself trusted*: the dashboard's logout
form passes on `Origin` (observed 302 above), and if trusted-but-buggy front code ever executes a
destructive same-origin POST, neither layer objects — the guard cannot tell "same-origin because a
user clicked" from "same-origin via an open-redirect-on-same-host chain". The comparison is **host
only** — no scheme, no port — fine for this plain-http PoC, must tighten under TLS (the class
comment says so). And the guard sits only on `/login` and `/logout`, because those are the only
state-changing front endpoints in this PoC; a grown front needs the same treatment on every one.

## 4. Verified platform facts vs common assumptions

**The CI3 `cookies` session driver does not exist in 3.1.13** (removed upstream in 3.1.0 — the
Dockerfile records this as a deliberate deviation). The driver's absence is provable in the running
container:

```text
$ podman exec legacy-ci3 ls /var/www/html/system/libraries/Session/drivers
Session_database_driver.php
Session_files_driver.php
Session_memcached_driver.php
Session_redis_driver.php
index.html
```

So a `sess_driver = 'cookies'` config cannot load its driver and fatals ("Session: Configured driver
'cookies' was not found." — the fatal itself `not verified`; the forced-absence is). The stack runs
CI3's default `files` driver (`$config['sess_driver'] = 'files'`, live `config.php:386`), which
keeps a real, inspectable `ci_session` cookie.

**`cookie_samesite` / `sess_samesite` exist in 3.1.13 and default to `Lax`** — a common "CI3 is too
old for SameSite" assumption is simply wrong:

```text
$ podman exec legacy-ci3 grep -n samesite /var/www/html/application/config/config.php
344:| 'sess_samesite'
388:$config['sess_samesite'] = 'Lax';
405:| 'cookie_samesite' = Cookie's samesite attribute (Lax, Strict or None)
416:$config['cookie_samesite'] 	= 'Lax';
```

and the browser actually receives it, from the stateless backend through the front:

```text
$ curl -sS -i -b $JAR http://localhost:8000/legacy/orders | grep -i '^set-cookie'
Set-Cookie: ci_session=<redacted>; expires=Fri, 27 Nov 2026 04:04:52 GMT; Max-Age=7200; path=/; httponly; samesite=lax
Set-Cookie: laravel-session=<redacted>; expires=Fri, 27 Nov 2026 04:04:52 GMT; Max-Age=7200; path=/; httponly; samesite=lax
```

**The front's session cookie is `laravel-session`, not `laravel_session`.** Laravel 11+ derives the
cookie name from a slug of `APP_NAME`; the Laravel 12 skeleton yields the hyphenated default, and
the jar agrees (check 7 greps for `laravel-session`).

**`SESSION_DRIVER=database` in the container's `.env` is the skeleton talking; compose wins.** The
image copies Laravel's stock `.env` (which says `database`), but compose injects a real environment
variable (`SESSION_DRIVER: ${SESSION_DRIVER:-file}`, `compose.yaml:24`) and env beats `.env`:

```text
$ podman exec laravel-front printenv SESSION_DRIVER
file
$ podman exec laravel-front grep -n '^SESSION_DRIVER' /var/www/html/.env
30:SESSION_DRIVER=database
$ podman exec laravel-front php artisan tinker --execute="echo config('session.driver'), PHP_EOL, config('session.cookie'), PHP_EOL;"
file
laravel-session
```

Sessions land on disk as files while the baked `database/database.sqlite` accumulates nothing:

```text
$ podman exec laravel-front ls -l /var/www/html/database/database.sqlite
-rw-r--r-- 1 root root 94208 Nov 26 23:12 /var/www/html/database/database.sqlite
$ podman exec laravel-front php -r '...sessions count...'
sessions_rows=0
$ podman exec laravel-front sh -c 'ls /var/www/html/storage/framework/sessions | wc -l'
6
```

**Known wart, left as-is:** that sqlite (94 KB, carrying the skeleton's `migrations`/`users`/
`sessions`/`cache`/`jobs` schema — observed via `sqlite_master`) is baked into the front image but
used by nothing: no migration runs at build, the driver is `file`, the `sessions` table stays empty
forever. Dead weight in an image layer. Per documentation-only scope the Dockerfile was not changed.

### The Host-header finding (fixed, regression-tested)

**What was wrong.** The proxy used to forward the client-controlled `Host` into the chain, and the
backend *has* to consume something like it: CI 3.1.13 has no native `X-Forwarded-Host` support, and
with `base_url = ''` its auto-detection builds URLs from `$_SERVER['SERVER_ADDR']` — the container's
private address, unroutable to the browser (see `Proxy_auth::adopt_base_url`'s comment). The answer
to *that* problem is `legacy-ci3-app/forwarded_host.php`, `require`d from `index.php` before the
framework loads, which adopts the first `X-Forwarded-Host` entry into `$_SERVER['HTTP_HOST']`.
Together the old chain read: client `Host` → front pass-through → `X-Forwarded-Host` → `HTTP_HOST` →
every `base_url()`/`site_url()` the legacy page emitted.

**The fix.** `LegacyProxyController` strips `host` and any client-supplied `x-forwarded-host`
(`REQUEST_HEADERS_TO_STRIP`) and writes `x-forwarded-host` itself from the **operator-declared** host
(`compose.yaml:28-34`, documented in `.env.example:12-17`): `PROXY_PUBLIC_HOST` when set, else
`localhost:$FRONT_HTTP_PORT` (`LegacyProxyController.php:123`), so a port change moves `base_url()`
with it. That default is derived in PHP rather than in compose because podman-compose 1.5.0 does not
expand a nested default — `${PROXY_PUBLIC_HOST:-localhost:${FRONT_HTTP_PORT:-8000}}` reaches the
container as the literal `localhost:${FRONT_HTTP_PORT:-8000}}` — so compose injects an empty string
and PHP reads empty as unset. The backend's adoption keeps a character-class guard
(`^[A-Za-z0-9.\-:]+$`) so the adopted host string is inert regardless.

**The proof.** An authenticated request with a spoofed `Host` must render the real base URL with
zero attacker-host occurrences. One trap makes the naive test pass vacuously: `curl -b jar` keys the
jar on the request Host, so with `Host: evil.example` it sends **no cookie at all** — the front's own
302-to-login then hides the leak for the wrong reason. Pass the cookie as an explicit `Cookie:`
header instead:

```text
$ p_value=$(awk -F'\t' '$6=="laravel-session"{print $7}' "$JAR" | tail -1)
$ curl -sS -o poison.html -w 'code=%{http_code}\n' -H 'Host: evil.example' -H "Cookie: laravel-session=$p_value" http://localhost:8000/legacy/orders
code=200
$ grep -E 'user_id=|username=|base_url=' poison.html
user_id=1
username=alice
base_url=http://localhost:8000/
$ grep -c 'evil\.example' poison.html
0
```

`code=200` matters as much as the clean body: it proves an authenticated legacy screen rendered, so
the absence of `evil.example` is the fix working, not an unauthenticated bounce. Pinned by `smoke`
check 15:

```text
PASS [15] spoofed Host not reflected in base_url (200 + localhost:8000 + no evil.example) observed=login=302 code=200 base_url=base_url=http://localhost:8000/ base_ok=yes evil_in_body=no
```

**`:80` here is the distro's `apache2`, not this PoC** — `http://localhost/` serves the *Apache2 Ubuntu
Default Page* from a boot-enabled distro `apache2`, not the PoC (`dpkg -l apache2` → `ii  apache2
2.4.66-2ubuntu2.8 amd64`; `systemctl is-enabled apache2` → `enabled`; `/etc/apache2/sites-enabled/000-default.conf`
→ `DocumentRoot /var/www/html`; `curl -w '%{http_code}' http://localhost/` → `200` is that page, while
`http://localhost:8000/` is the Laravel front; default port `${FRONT_HTTP_PORT:-8000}` — move it or disable apache2).

## Defects and warts deliberately left in place

One defect found while writing this was worth fixing rather than leaving, so it is fixed and pinned:

- **`/dashboard` was not gated — fixed, pinned by check 16.**
  `routes/web.php:18` attaches `front.session`, but the original `EnsureFrontSession::handle` only
  redirected when the path is a protected *legacy* path, so an anonymous request rendered the front's
  own dashboard with empty identity. Observed before the fix, and after it:

  ```text
  $ curl -sS -o /dev/null -w 'GET /dashboard (no session) code=%{http_code}\n' http://localhost:8000/dashboard
  GET /dashboard (no session) code=200   # before the fix
  $ curl -sS -o /dev/null -w 'GET /dashboard (no session) code=%{http_code} redirect=%{redirect_url}\n' http://localhost:8000/dashboard
  GET /dashboard (no session) code=302 redirect=http://localhost:8000/login   # after the fix
  $ curl -sS -b jar -o /dev/null -w 'GET /dashboard (authenticated) code=%{http_code}\n' http://localhost:8000/dashboard
  GET /dashboard (authenticated) code=200
  ```

  The fix is one middleware condition: a non-legacy path is now gated unconditionally (the middleware
  is route-local — attaching it is the route author's declaration), while a legacy path still defers
  to `auth_poc.protected_legacy_paths`, so the CI3 welcome screen stays public and the front still
  agrees with the backend's `MY_Controller` rule. The legacy boundary was never affected (every
  protected legacy screen HMAC-verifies independently) — the bug was the PoC's own demo surface
  claiming "Logged in" to an anonymous visitor. Check 16 pins both halves so the fix cannot rot into
  a blanket redirect either:

  ```text
  PASS [16] anonymous /dashboard is 302 to /login, authenticated /dashboard is 200 observed=anon_code=302 location=http://localhost:8000/login login=302 auth_code=200
  ```

The warts that are deliberately *left in place*:

- **The baked, inert `database/database.sqlite`** — described in §4; harmless, but should be deleted
  from the front image the next time someone touches the Dockerfile.
- **Plaintext PoC credentials** (`config/auth_poc.php`, `PROXY_SHARED_SECRET`, CI3's
  `encryption_key`) — all must be replaced before any real deployment; the comparison paths are
  `hash_equals`/HMAC so the reviewed code shape is the one a deployment keeps.
- **`csrf_protection` stays FALSE on the backend even in session mode** — a proxied legacy form POST
  into a session-mode backend has neither Laravel's token nor CI3's. The PoC has no legacy write
  forms; a real migration must decide per form, with §2's state limits in view.
