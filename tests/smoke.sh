#!/usr/bin/env bash
# P0 acceptance gate for the Laravel-front / CodeIgniter-3.1.13 strangler-fig PoC.
#
# Turns the manual auth-check / auth-check-session walkthrough into one repeatable command:
# 15 numbered checks, one PASS/FAIL line each (observed value inline), then a summary.
#
# Constraints baked in here:
#   * podman only -- this host has no `docker` binary.
#   * No PHP on the host (8.5.4 without mbstring/curl/dom/xml, no composer): every PHP
#     statement is executed with `podman exec laravel-front php ...`.
#   * No `set -e`: a failing check must not abort the run, because every check has to be
#     reported and the EXIT trap must survive long enough to restore stateless mode.
#   * Cookie jars and temp files live in a mktemp -d directory, never in the repo tree.
set -uo pipefail

REPO_ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
cd -- "$REPO_ROOT" || exit 1

PODMAN=${PODMAN:-podman}
COMPOSE=${COMPOSE:-podman-compose}
# The published front port and the public host must match what podman-compose actually published, so
# both are resolved the same way compose resolves them: exported env first, else the repo-root .env
# compose interpolates from, else the compose default. Otherwise checks 4/10/15 would assert a target
# the stack is not serving on.
env_or_dotenv() {
	local key=$1 val=${!1:-} line
	if [ -z "$val" ] && [ -f "$REPO_ROOT/.env" ]; then
		line=$(sed -n "s/^${key}=//p" "$REPO_ROOT/.env" | tail -1)
		[ -n "$line" ] && val=$line
	fi
	printf '%s' "$val"
}
PORT=$(env_or_dotenv FRONT_HTTP_PORT)
PORT=${PORT:-8000}
PUBLIC_HOST=$(env_or_dotenv PROXY_PUBLIC_HOST)
PUBLIC_HOST=${PUBLIC_HOST:-localhost:${PORT}}
BASE_URL=${BASE_URL:-http://localhost:${PORT}}
TIMEOUT=15
TOTAL=16

passed=0
failed=0

WORKDIR=$(mktemp -d)
JAR="$WORKDIR/jar.txt"
JAR_SESSION="$WORKDIR/jar-session.txt"
# Non-zero only while the backend is left in PROXY_SYNC_MODE=session, so the EXIT trap
# puts it back even if the script is killed or fails in the middle of check 14.
session_mode=0

pass() {
	printf 'PASS [%s] %s observed=%s\n' "$1" "$2" "$3"
	passed=$((passed + 1))
}

fail() {
	printf 'FAIL [%s] %s expected=%s got=%s\n' "$1" "$2" "$3" "$4"
	failed=$((failed + 1))
}

recreate() {
	PROXY_SYNC_MODE=$1 "$COMPOSE" up -d --force-recreate >&2 || return 1
	wait_for_front || return 1
	wait_for_proxy
}

# NOTE: both services, not just legacy-ci3: podman refuses to remove a container another
#       one depends_on, so a single-service recreate dies with "has dependent containers".
restore_stateless() {
	recreate stateless
}

on_exit() {
	local rc=$?
	if [ "$session_mode" -ne 0 ]; then
		printf 'NOTE: restoring PROXY_SYNC_MODE=stateless on legacy-ci3\n' >&2
		if ! restore_stateless; then
			printf 'WARN: stateless restore failed; run `make up` before the next check\n' >&2
		fi
	fi
	rm -rf -- "$WORKDIR"
	exit "$rc"
}
trap on_exit EXIT

# Poll the front's own welcome page until it answers 200 (bounded, never hangs).
wait_for_front() {
	local tries=${1:-40} code=000
	while [ "$tries" -gt 0 ]; do
		code=$(curl -sS -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' "$BASE_URL/" 2>/dev/null)
		[ "${code:-000}" = "200" ] && return 0
		tries=$((tries - 1))
		sleep 1
	done
	return 1
}

# The front answers on `/` before the back's Apache is ready, so gate on the proxied
# route too: unauthenticated /legacy/orders is a 302 in both sync modes, a 5xx means the
# back is still booting.
wait_for_proxy() {
	local tries=${1:-30} code=000
	while [ "$tries" -gt 0 ]; do
		code=$(code_of "$BASE_URL/legacy/orders")
		[ "$code" = "302" ] && return 0
		tries=$((tries - 1))
		sleep 1
	done
	return 1
}

# GET status code of $1; $2 (optional) is a cookie jar to send.
code_of() {
	local url=$1 jar=${2:-} code
	if [ -n "$jar" ]; then
		code=$(curl -sS -b "$jar" -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' "$url" 2>/dev/null)
	else
		code=$(curl -sS -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' "$url" 2>/dev/null)
	fi
	printf '%s' "${code:-000}"
}

# Log in as alice through the front. CrossOriginGuard (not CSRF) guards /login, so both
# the Origin header and X-Requested-With are mandatory or the POST is a 403.
login() {
	local jar=$1 code
	code=$(curl -sS -i -c "$jar" -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' \
		-X POST \
		-H "Origin: ${BASE_URL}" \
		-H 'X-Requested-With: XMLHttpRequest' \
		-d 'user=alice&password=poc-alice' \
		"$BASE_URL/login" 2>/dev/null)
	printf '%s' "${code:-000}"
}

# Same two headers guard /logout too.
logout() {
	local jar=$1 code
	code=$(curl -sS -b "$jar" -c "$jar" -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' \
		-X POST \
		-H "Origin: ${BASE_URL}" \
		-H 'X-Requested-With: XMLHttpRequest' \
		"$BASE_URL/logout" 2>/dev/null)
	printf '%s' "${code:-000}"
}

# Protected screen through the front, with the jar in $1 (empty arg = unauthenticated).
orders_body() {
	local jar=${1:-}
	if [ -n "$jar" ]; then
		curl -sS -b "$jar" --max-time "$TIMEOUT" "$BASE_URL/legacy/orders" 2>/dev/null
	else
		curl -sS --max-time "$TIMEOUT" "$BASE_URL/legacy/orders" 2>/dev/null
	fi
}

# Run a backend forgery probe inside the front container; print every `status=` it emitted
# (rawcookie prints two: through-front and direct-to-backend).
probe_status() {
	local out
	out=$("$PODMAN" exec laravel-front php /var/www/html/tests/sign_probe.php "$1" 2>&1)
	printf '%s' "$out" | sed -n 's/^status=\([0-9][0-9]*\)$/\1/p' | paste -sd ',' -
}

# ---------------------------------------------------------------------------
printf 'POC smoke: %s via %s\n' "$BASE_URL" "$COMPOSE" >&2

# 1. both containers running (one `make up` retry before failing)
running=$("$PODMAN" ps --format '{{.Names}}' 2>/dev/null)
if ! grep -qx 'laravel-front' <<<"$running" || ! grep -qx 'legacy-ci3' <<<"$running"; then
	printf 'NOTE: a container is missing, running `make up` once\n' >&2
	make -C "$REPO_ROOT" up >&2
	wait_for_front
	running=$("$PODMAN" ps --format '{{.Names}}' 2>/dev/null)
fi
missing=''
grep -qx 'laravel-front' <<<"$running" || missing="$missing laravel-front"
grep -qx 'legacy-ci3' <<<"$running" || missing="$missing legacy-ci3"
up_names=$(printf '%s' "$running" | paste -sd ' ' -)
if [ -z "$missing" ]; then
	pass 1 "both containers running" "$up_names"
else
	fail 1 "both containers running" "laravel-front legacy-ci3" "${up_names}(missing:$missing)"
fi

# 2. the front serves its own page
front_code=$(code_of "$BASE_URL/")
if [ "$front_code" = "200" ]; then
	pass 2 "GET / on the front is 200" "$front_code"
else
	fail 2 "GET / on the front is 200" "200" "$front_code"
fi

# 3. /legacy/ is proxied to the real CI3; public, no login needed by design
welcome=$(curl -sS --max-time "$TIMEOUT" "$BASE_URL/legacy/" 2>/dev/null | grep -c 'Welcome to CodeIgniter')
if [ "$welcome" -ge 1 ]; then
	pass 3 "GET /legacy/ body has 'Welcome to CodeIgniter'" "matches=$welcome"
else
	fail 3 "GET /legacy/ body has 'Welcome to CodeIgniter'" ">=1 match" "matches=$welcome"
fi

# 4. only the front publishes a host port
port_lines=$("$PODMAN" ps --format '{{.Names}} {{.Ports}}' 2>/dev/null)
front_line=$(grep '^laravel-front ' <<<"$port_lines")
legacy_line=$(grep '^legacy-ci3 ' <<<"$port_lines")
if [[ "$legacy_line" == *80/tcp* && "$legacy_line" != *'0.0.0.0:'* && "$front_line" == *"127.0.0.1:${PORT}->80/tcp"* && "$front_line" != *'0.0.0.0:'* ]]; then
	pass 4 "back unpublished, front loopback-only on ${PORT}" "${front_line} | ${legacy_line}"
else
	fail 4 "back has 80/tcp without 0.0.0.0:, front has 127.0.0.1:${PORT}->80/tcp without 0.0.0.0:" \
		"front=127.0.0.1:${PORT}->80/tcp, back=80/tcp only" "${front_line} | ${legacy_line}"
fi

# 5. vendored CI3 version
ci_version=$("$PODMAN" exec legacy-ci3 grep -m1 CI_VERSION /var/www/html/system/core/CodeIgniter.php 2>/dev/null)
if [[ "$ci_version" == *3.1.13* ]]; then
	pass 5 "CI_VERSION in the back container" "$ci_version"
else
	fail 5 "CI_VERSION in the back container" "*3.1.13*" "${ci_version:-not found}"
fi

# 6. protected screen with no front session bounces to the login page
anon_code=$(code_of "$BASE_URL/legacy/orders")
if [ "$anon_code" = "302" ]; then
	pass 6 "GET /legacy/orders unauthenticated is 302" "$anon_code"
else
	fail 6 "GET /legacy/orders unauthenticated is 302" "302" "$anon_code"
fi

# 7. login through the front sets the laravel-session cookie
login_code=$(login "$JAR")
jar_lines=$(grep -c 'laravel-session' "$JAR" 2>/dev/null)
if [ "$login_code" = "302" ] && [ "$jar_lines" -ge 1 ]; then
	pass 7 "POST /login as alice is 302 + laravel-session in jar" "code=$login_code jar_matches=$jar_lines"
else
	fail 7 "POST /login is 302 and jar holds laravel-session" "code=302 jar_matches>=1" "code=$login_code jar_matches=$jar_lines"
fi

# 8. identity rebuilt from the signed headers in stateless mode
body=$(orders_body "$JAR")
body_code=$(code_of "$BASE_URL/legacy/orders" "$JAR")
missing_fields=''
for want in 'user_id=1' 'username=alice' 'role=admin' 'sync_mode=stateless'; do
	grep -qF "$want" <<<"$body" || missing_fields="$missing_fields $want"
done
seen=$(grep -oE 'user_id=[0-9]+|username=[a-z]+|role=[a-z]+|sync_mode=[a-z]+' <<<"$body" | paste -sd ',' -)
if [ "$body_code" = "200" ] && [ -z "$missing_fields" ]; then
	pass 8 "GET /legacy/orders authenticated rebuilds alice/1/admin stateless" "code=$body_code $seen"
else
	fail 8 "GET /legacy/orders 200 with user_id=1 username=alice role=admin sync_mode=stateless" \
		"code=200 all four fields" "code=$body_code ${seen}(missing:$missing_fields)"
fi

# 9. stateless re-derivation: the same jar keeps working with no new login
repeat=''
repeat_ok=1
for i in 1 2; do
	rc=$(code_of "$BASE_URL/legacy/orders" "$JAR")
	rb=$(orders_body "$JAR")
	ruid=$(grep -oE 'user_id=[0-9]+' <<<"$rb" | head -1)
	repeat="$repeat try$i:code=$rc,$ruid"
	{ [ "$rc" = "200" ] && [ "$ruid" = "user_id=1" ]; } || repeat_ok=0
done
if [ "$repeat_ok" -eq 1 ]; then
	pass 9 "same session repeated twice stays 200/user_id=1" "${repeat# }"
else
	fail 9 "repeated requests stay 200 with user_id=1" "try1:code=200,user_id=1 try2:code=200,user_id=1" "${repeat# }"
fi

# 10. X-Forwarded-Host correction reached CI3's base_url
base_line=$(grep -oE 'base_url=[^ <]*' <<<"$body" | head -1)
leak=$(grep -c 'legacy-ci3' <<<"$body")
if [ "$base_line" = "base_url=http://${PUBLIC_HOST}/" ] && [ "$leak" -eq 0 ]; then
	pass 10 "CI3 base_url uses the host, no backend hostname leak" "$base_line leak=0"
else
	fail 10 "base_url=http://${PUBLIC_HOST}/ and no 'legacy-ci3' in body" \
		"base_url=http://${PUBLIC_HOST}/ leak=0" "${base_line:-base_url absent} leak=$leak"
fi

# 11. logout really ends the front session
logout_code=$(logout "$JAR")
after_logout=$(code_of "$BASE_URL/legacy/orders" "$JAR")
if [ "$logout_code" = "302" ] && [ "$after_logout" = "302" ]; then
	pass 11 "logout 302 and protected screen 302 again" "logout=$logout_code after=$after_logout"
else
	fail 11 "logout 302 then protected screen 302" "logout=302 after=302" "logout=$logout_code after=$after_logout"
fi

# 12. forgery guards straight against the backend
guards='badsig:403 replay:403 tamperedrole:403 noheaders:401'
guard_obs=''
guards_ok=1
for probe in badsig replay tamperedrole noheaders; do
	want=403
	[ "$probe" = "noheaders" ] && want=401
	got=$(probe_status "$probe")
	guard_obs="$guard_obs $probe=$got"
	{ [ "$got" = "$want" ]; } || guards_ok=0
done
if [ "$guards_ok" -eq 1 ]; then
	pass 12 "forged signature/replay/role rejected, anonymous rejected (403 403 403 401)" "${guard_obs# }"
else
	fail 12 "badsig=403 replay=403 tamperedrole=403 noheaders=401" \
		"$guards" "${guard_obs# }"
fi

# 13. cookie fidelity: an opaque ci_session cookie survives the front untouched
rawcode=$(probe_status rawcookie)
raw_bad=$(printf '%s' "$rawcode" | tr ',' '\n' | grep -vc '^200$')
if [ -n "$rawcode" ] && [ "$raw_bad" -eq 0 ]; then
	pass 13 "rawcookie probe reaches the back through the front" "statuses=$rawcode"
else
	fail 13 "rawcookie probe all statuses 200" "200 (or 200,200)" "statuses=${rawcode:-no output}"
fi

# 14. session mode round-trip, then restore stateless
s14_ok=1
s14_detail=''

printf 'NOTE: recreating the stack with PROXY_SYNC_MODE=session\n' >&2
session_mode=1
if ! recreate session; then
	s14_ok=0
	s14_detail='recreate(session) or readiness wait failed'
fi

if [ "$s14_ok" -eq 1 ]; then
	s_login=$(login "$JAR_SESSION")
	s_raw=$(curl -sS -i -b "$JAR_SESSION" -c "$JAR_SESSION" --max-time "$TIMEOUT" \
		"$BASE_URL/legacy/orders" 2>/dev/null)
	s_code=$(curl -sS -b "$JAR_SESSION" -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' \
		"$BASE_URL/legacy/orders" 2>/dev/null)
	s_sync=$(grep -oE 'sync_mode=[a-z]+' <<<"$s_raw" | head -1)
	s_cookie=$(grep -i '^set-cookie: ci_session=' <<<"$s_raw" | head -1)
	s_value=$(sed -n 's/^[Ss]et-[Cc]ookie: ci_session=\([^;]*\).*/\1/p' <<<"$s_cookie" | head -1)
	# A raw CI3 id is 40 hex chars; an encrypted Laravel cookie would start with the base64
	# of a JSON object ("eyJ").
	s_raw_id=yes
	grep -q 'eyJ' <<<"$s_value" && s_raw_id=no
	s_lax=no
	grep -qi 'samesite=lax' <<<"$s_cookie" && s_lax=yes
	s_detail="login=$s_login code=${s_code:-000} ${s_sync:-sync_mode absent} raw_id=$s_raw_id samesite_lax=$s_lax set_cookie[${s_cookie:-NONE}]"
	{
		[ "$s_login" = "302" ] && [ "${s_code:-000}" = "200" ] &&
			[ "$s_sync" = "sync_mode=session" ] && [ -n "$s_value" ] &&
			[ "$s_raw_id" = "yes" ] && [ "$s_lax" = "yes" ]
	} || { s14_ok=0; s14_detail="$s_detail"; }

	printf 'NOTE: restoring PROXY_SYNC_MODE=stateless\n' >&2
	if ! restore_stateless; then
		s14_ok=0
		s14_detail="$s_detail restore=FAILED"
	fi

	if [ "$s14_ok" -eq 1 ]; then
		rm -f "$JAR_SESSION"
		r_login=$(login "$JAR_SESSION")
		r_body=$(orders_body "$JAR_SESSION")
		r_sync=$(grep -oE 'sync_mode=[a-z]+' <<<"$r_body" | head -1)
		[ "$r_login" = "302" ] && [ "$r_sync" = "sync_mode=stateless" ] || {
			s14_ok=0
			s14_detail="$s_detail restored_login=$r_login ${r_sync:-sync_mode absent}"
		}
		s14_detail="$s_detail restored=${r_sync:-absent}"
	fi
	session_mode=0
fi

if [ "$s14_ok" -eq 1 ]; then
	pass 14 "session mode emits a raw ci_session cookie, then stateless is restored" "$s_detail"
else
	fail 14 "sync_mode=session + raw ci_session Set-Cookie (no eyJ, samesite=lax) + stateless restored" \
		"sync_mode=session raw ci_session samesite=lax then sync_mode=stateless" "${s_detail:-recreate failed}"
fi

# 15. Host header poisoning: the front must never pass a client-controlled Host to the legacy app,
#     which turns X-Forwarded-Host into CI3's base_url(). The cookie is sent as an explicit
#     "Cookie:" header, NOT -b: curl keys a jar on the request Host, so -b would send nothing to a
#     spoofed Host and this check would pass vacuously on an unauthenticated 302.
p_jar="$WORKDIR/jar-poison.txt"
p_login=$(login "$p_jar")
p_value=$(awk -F'\t' '$6=="laravel-session"{print $7}' "$p_jar" | tail -1)
: > "$WORKDIR/poison.html"
p_code=$(curl -sS -o "$WORKDIR/poison.html" --max-time "$TIMEOUT" -w '%{http_code}' \
	-H 'Host: evil.example' \
	-H "Cookie: laravel-session=$p_value" \
	"$BASE_URL/legacy/orders" 2>/dev/null)
p_body=$(<"$WORKDIR/poison.html")
p_base=$(grep -oE 'base_url=[^ <]*' <<<"$p_body" | head -1)
p_base_ok=no
[ "${p_base:-absent}" = "base_url=http://${PUBLIC_HOST}/" ] && p_base_ok=yes
p_leak=no
grep -qF 'evil.example' <<<"$p_body" && p_leak=yes
p_obs="login=$p_login code=${p_code:-000} base_url=${p_base:-absent} base_ok=$p_base_ok evil_in_body=$p_leak"
if [ "${p_code:-000}" = "200" ] && [ "$p_base_ok" = "yes" ] && [ "$p_leak" = "no" ]; then
	pass 15 "spoofed Host not reflected in base_url (200 + ${PUBLIC_HOST} + no evil.example)" "$p_obs"
else
	fail 15 "code=200 with base_url=http://${PUBLIC_HOST}/ and no 'evil.example' in body" \
		"code=200 base_ok=yes evil_in_body=no" "$p_obs"
fi

# 16. The front's own gate: /dashboard carries front.session, so EnsureFrontSession must redirect an
#     anonymous hit even though it is not a legacy path (the original body only ever matched the
#     legacy mount, which made /dashboard a silent 200 with empty identity cells). Both halves are
#     asserted: 302 + Location ending in /login while anonymous, and 200 with a live session, so the
#     fix cannot pass by simply routing everybody to /login.
d_code=$(code_of "$BASE_URL/dashboard")
d_loc=$(curl -sS -o /dev/null -D - --max-time "$TIMEOUT" "$BASE_URL/dashboard" 2>/dev/null |
	awk 'tolower($1)=="location:"{print $2}' | tr -d '\r' | tail -1)
d_login=$(login "$JAR")
d_auth=$(code_of "$BASE_URL/dashboard" "$JAR")
d_loc_ok=no
case "$d_loc" in */login) d_loc_ok=yes ;; esac
d_obs="anon_code=$d_code location=${d_loc:-absent} login=$d_login auth_code=$d_auth"
if [ "$d_code" = "302" ] && [ "$d_loc_ok" = "yes" ] && [ "$d_auth" = "200" ]; then
	pass 16 "anonymous /dashboard is 302 to /login, authenticated /dashboard is 200" "$d_obs"
else
	fail 16 "anon /dashboard 302 + Location ending /login + authenticated /dashboard 200" \
		"anon=302 location=*/login authed=200" "$d_obs"
fi

# ---------------------------------------------------------------------------
printf 'RESULT: %s/%s passed\n' "$passed" "$TOTAL"
[ "$failed" -eq 0 ] || exit 1
exit 0
