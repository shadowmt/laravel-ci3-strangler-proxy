# Strangler-Fig PoC — Laravel 12 in front, CodeIgniter 3.1.13 behind

日本語版: [README.md](README.md)

A two-container proof of concept for strangling a legacy CodeIgniter 3 application behind a Laravel
front. `laravel-front` (Laravel 12) owns login, the session and therefore all authority; `/legacy`
is reverse-proxied to a real CodeIgniter 3.1.13 app (`legacy-ci3`) that publishes **no host port**
and verifies the front's assertions by HMAC itself. The protected legacy screen
(`controllers/Orders.php`) has no front-aware code — the session it reads was rebuilt from signed
headers milliseconds before it ran.

What the PoC proves, each pinned by the acceptance gate:

- A front can authenticate a visitor and safely delegate a URL subtree to a legacy app **without
  sharing a session store**: the backend re-derives identity per request from HMAC-signed `X-Proxy-*`
  headers and refuses anything it cannot verify.
- Logout propagation is **structural, not a protocol**: with no authoritative backend session, a
  dead front session means nothing to revoke — the next proxied request bounces at the front (check 11).
- The whole story is one command: `make smoke` → `RESULT: 16/16 passed`.

## Architecture

```mermaid
flowchart LR
    B["Browser"]
    subgraph FRONT["laravel-front - Laravel 12 - the trust boundary"]
        F1["web group: StartSession; cookie encryption with ci_session excepted"]
        F2{"front.session gate: session holds user_id?"}
        F3["LegacyProxyController: strip hop-by-hop headers, Host, client X-Proxy-* headers"]
        F4["sign user_id, role, timestamp, METHOD, upstream path with HMAC-SHA256"]
    end
    subgraph NET["ci3-internal network - internal true, no route to host or internet"]
        R1["legacy-ci3 - CodeIgniter 3.1.13 - no published port"]
        R2["Proxy_auth hook: 401 when headers are missing, 403 when HMAC or TTL fails"]
        R3["rebuild the CI3 session from the verified headers, then serve the untouched screen"]
    end
    LOGIN["302 to /login - the request never leaves the front"]
    B -->|"GET /legacy/orders"| F1
    F1 --> F2
    F2 -->|"no"| LOGIN
    F2 -->|"yes"| F3 --> F4
    F4 -->|"signed request"| R1 --> R2 --> R3
    R3 -->|"response, raw ci_session cookie passes through untouched"| B
```

The trust boundary is the front: it is the only writer of `X-Proxy-*` and `X-Forwarded-Host`, and
nothing reaches the backend except through it (check 4; the backend's container IP is unroutable).

## Requirements

- **podman + podman-compose only** (no `docker` binary on this host; verified with podman 5.7.0).
- No host PHP or composer (host PHP 8.5.4 lacks mbstring/curl/dom/xml). Both frameworks are built
  inside the images (`composer create-project` stage / GitHub tarball `ADD`+`tar`); nothing is bind-mounted.

## Quickstart

```bash
cp .env.example .env   # optional: compose.yaml carries the identical defaults
make up                # podman-compose up -d --build --force-recreate (first run pulls base images)
# the complete Makefile target set: build, up, down, logs, smoke, auth-check, auth-check-session
```

To publish the front on another host port, set `FRONT_HTTP_PORT` (default `8000`) — e.g.
`FRONT_HTTP_PORT=8081 make up`. The legacy `base_url()` tracks that port automatically
(`PROXY_PUBLIC_HOST` resolves to `localhost:<FRONT_HTTP_PORT>` when unset; an explicit value wins).

| URL | what it shows |
|---|---|
| `http://localhost:8000/` | Laravel front landing page |
| `http://localhost:8000/login` | DB-less login — `alice / poc-alice` (admin), `bob / poc-bob` (staff) |
| `http://localhost:8000/dashboard` | the front's own identity screen |
| `http://localhost:8000/legacy/` | stock CI3 welcome page — public by design (see hook-bypass note) |
| `http://localhost:8000/legacy/orders` | protected legacy screen: identity rebuilt per request |

## Run it and verify

Real `make smoke` output, pasted verbatim (check 14's `ci_session` value is masked per the secrets
policy; the check asserts a raw 40-hex CI3 id with `samesite=lax`; check 1 lists every container on
this shared podman host, and this paste drops the containers unrelated to the PoC).

```text
PASS [1] both containers running observed=legacy-ci3 laravel-front
PASS [2] GET / on the front is 200 observed=200
PASS [3] GET /legacy/ body has 'Welcome to CodeIgniter' observed=matches=2
PASS [4] back unpublished, front loopback-only on 8000 observed=laravel-front 127.0.0.1:8000->80/tcp | legacy-ci3 80/tcp
PASS [5] CI_VERSION in the back container observed=	const CI_VERSION = '3.1.13';
PASS [6] GET /legacy/orders unauthenticated is 302 observed=302
PASS [7] POST /login as alice is 302 + laravel-session in jar observed=code=302 jar_matches=1
PASS [8] GET /legacy/orders authenticated rebuilds alice/1/admin stateless observed=code=200 user_id=1,username=alice,role=admin,sync_mode=stateless
PASS [9] same session repeated twice stays 200/user_id=1 observed=try1:code=200,user_id=1 try2:code=200,user_id=1
PASS [10] CI3 base_url uses the host, no backend hostname leak observed=base_url=http://localhost:8000/ leak=0
PASS [11] logout 302 and protected screen 302 again observed=logout=302 after=302
PASS [12] forged signature/replay/role rejected, anonymous rejected (403 403 403 401) observed=badsig=403 replay=403 tamperedrole=403 noheaders=401
PASS [13] rawcookie probe reaches the back through the front observed=statuses=200,200
PASS [14] session mode emits a raw ci_session cookie, then stateless is restored observed=login=302 code=200 sync_mode=session raw_id=yes samesite_lax=yes set_cookie[Set-Cookie: ci_session=<redacted>; expires=Sat, 28 Nov 2026 01:47:56 GMT; Max-Age=7200; path=/; httponly; samesite=lax
PASS [15] spoofed Host not reflected in base_url (200 + localhost:8000 + no evil.example) observed=login=302 code=200 base_url=base_url=http://localhost:8000/ base_ok=yes evil_in_body=no
PASS [16] anonymous /dashboard is 302 to /login, authenticated /dashboard is 200 observed=anon_code=302 location=http://localhost:8000/login login=302 auth_code=200
RESULT: 16/16 passed
```

## What the gate proves

| # | assertion | why it matters |
|---|---|---|
| 1 | both containers running | the topology exists as described |
| 2 | `GET /` on the front is 200 | Laravel itself is healthy |
| 3 | `/legacy/` renders "Welcome to CodeIgniter" with an empty cookie jar | the stock `Welcome` controller extends `CI_Controller`, so no headers are required — the hook-bypass hazard kept visible |
| 4 | back has `80/tcp` with no `0.0.0.0:` mapping; front has `127.0.0.1:8000->80/tcp` and never `0.0.0.0:` | only the front is reachable from the host, and only from this machine |
| 5 | `CI_VERSION = '3.1.13'` inside the back container | the legacy app is real, not a stub |
| 6 | unauthenticated `/legacy/orders` is 302 | the front refuses before signing anything |
| 7 | login is 302 and drops `laravel-session` in the jar | the front's session is the credential |
| 8 | proxied screen rebuilds `user_id=1 username=alice role=admin sync_mode=stateless` | the projection pattern works end to end |
| 9 | same jar, two more requests, still 200 / `user_id=1` | stateless re-derivation needs no backend memory |
| 10 | CI3 renders `base_url=http://localhost:8000/`, zero `legacy-ci3` leaks | X-Forwarded-Host correction reached `base_url()` |
| 11 | logout 302, then the protected screen 302s again | logout propagation is structural |
| 12 | badsig/replay/tamperedrole 403, noheaders 401, direct to the backend | the guards are the backend's own, not the proxy's |
| 13 | a sentinel `ci_session` survives the front byte-for-byte | Laravel never encrypts the legacy cookie |
| 14 | session mode emits a raw `ci_session` (`samesite=lax`), then stateless is restored | the contrast mode works and cleanup is real |
| 15 | spoofed `Host: evil.example` never reaches `base_url()` | the Host-poisoning fix is pinned |
| 16 | anonymous `/dashboard` is 302 with `Location` ending `/login`; authenticated it is 200 | the gate covers the front's own declared routes, not just the legacy mount |

## Security findings this PoC encodes

- **Host-header poisoning (fixed, regression-tested).** CI 3.1.13 has no `X-Forwarded-Host` support
  and `forwarded_host.php` adopts it into `$_SERVER['HTTP_HOST']`; a client `Host` used to leak into
  every legacy `base_url()`. The front now sends only the operator-declared host (`PROXY_PUBLIC_HOST`,
  or `localhost:<FRONT_HTTP_PORT>` when unset) and strips the client's own — check 15, deep dive §4.
- **Client `X-Proxy-*` headers are stripped before the front signs its own** — nobody walks in with
  `X-Proxy-Role: admin`; check 12 probes the backend's own guards (forgery/replay/role 403, anonymity
  401; HMAC over `user_id|role|timestamp|METHOD|upstream_path`, −60s/+5s window, `hash_equals`).
- **The hook-bypass hazard is asserted, not papered over.** Only `MY_Controller` subclasses are
  protected; the stock `Welcome` is deliberately reachable with an empty jar (check 3) — in a real
  migration every missed controller is an unauthenticated hole, invisible from the outside.
- **Session-stored CSRF tokens cannot work here** (the backend session dies every request); the front's
  `CrossOriginGuard` replaces them for `/login` and `/logout` (§3).
- **One gate flaw found while writing this README — then fixed and pinned.** `EnsureFrontSession` only
  ever matched legacy paths, so the `front.session` attached to `GET /dashboard` was a no-op: anonymous
  hits rendered the front's own dashboard with empty identity cells (200, observed). Now any non-legacy
  route carrying the middleware is gated unconditionally, and legacy paths still defer to
  `protected_legacy_paths`. Both halves — anon 302→`/login`, session 200 — are pinned by check 16.

## Design decisions at a glance

| decision | choice | rationale (deep dive) |
|---|---|---|
| identity transport | HMAC-signed `X-Proxy-*` headers | backend verifies itself; no shared session store → [deep dive](docs/architecture.md#the-stack-as-built) |
| backend session | stateless projection, rebuilt every request; logout = front stops signing, no revoke endpoint | structural propagation, trust stays one-way → [§1](docs/architecture.md#1-logout-propagation--4-candidate-mechanisms-compared) |
| CSRF | `CrossOriginGuard`: same-origin `Origin`/`Referer` or `X-Requested-With`, state-changing verbs only | a session-stored token is structurally unavailable → [§3](docs/architecture.md#3-csrf-without-a-session-stored-token) |
| host header | operator-declared `PROXY_PUBLIC_HOST` (else derived from `FRONT_HTTP_PORT`), never client-derived | CI3 adopts `X-Forwarded-Host` into `base_url()` → [§4](docs/architecture.md#4-verified-platform-facts-vs-common-assumptions) |
| CI3 session driver | `files` | the `cookies` driver does not exist in 3.1.13 → [§4](docs/architecture.md#4-verified-platform-facts-vs-common-assumptions) |
| front session cookie | `laravel-session` (hyphen) | Laravel 11+ slug, not `laravel_session` → [§4](docs/architecture.md#4-verified-platform-facts-vs-common-assumptions) |
| framework vendoring | build-time, inside the images | repo stays framework-free; Windows bind-mount ownership traps → [the stack as built](docs/architecture.md#the-stack-as-built) |

## Limitations — stated plainly

- **`http://localhost/` is the distro's page, not this PoC.** On a Windows system running WSL, the `apache2` service—if enabled within a distribution upon startup—will serve the "Apache2 Ubuntu Default Page" on port 80; the PoC's landing page is
  `http://localhost:8000/` by default. Move the PoC off `8000` with `FRONT_HTTP_PORT` (the legacy
  `base_url()` tracks it), or disable that `apache2` if you want `:80`.
- **The gate is route-local, not default-deny.** `routes/web.php:18` attaches `front.session`, but the
  original `EnsureFrontSession` only redirected for legacy paths — anonymous `GET /dashboard` said
  "Logged in" to nobody (200, observed before the fix). Fixed: any non-legacy route carrying the
  middleware is now gated unconditionally, and check 16 pins both directions. What remains is the
  smaller lesson — a *new* front route registered without `front.session` is public by design; every
  screen has to opt in.
- **Plaintext users** in `laravel-app/config/auth_poc.php` — acceptable only because the published port
  is bound to `127.0.0.1` (check 4 pins it), so the login page is never reachable from another machine;
  comparisons still use `hash_equals` to keep the reviewed code path honest.
- **The single static shared secret (`PROXY_SHARED_SECRET`) is the whole trust boundary**: no
  rotation, no key ids; a leak mints any identity for any path. The −60s/+5s TTL window makes
  **clock agreement a correctness dependency**.
- The backend is unreachable from the host **only** because the port mapping is absent and the
  network is `internal: true` (check 4 pins it) — a deployment promise, not a code property.
- `CrossOriginGuard` compares hostnames only (no scheme/port) — adequate for plain http, must tighten
  under TLS. Not a security audit: no rate limiting, no security headers, no `Secure` cookie flag;
  the 16 checks assert enumerated behaviours, not the absence of others.
- The front image bakes an unused `database/database.sqlite` (inert: observed `sessions_rows=0`, and
  the effective session driver is `file`). Known wart, left in place.

## Secrets policy

`PROXY_SHARED_SECRET=poc-super-secret-change-me` is the PoC default in `compose.yaml`/`.env.example`
so the stack runs out of the box. **Change it before any real deployment.** Session tokens
(`laravel-session`, `ci_session`) are never reproduced in this repo's docs.

## Further reading

Deep dive — logout-mechanism comparison, projection side effects, the CSRF argument, platform facts: [`docs/architecture.md`](docs/architecture.md).
