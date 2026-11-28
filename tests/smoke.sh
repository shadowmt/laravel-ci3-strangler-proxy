#!/usr/bin/env bash
# Laravelフロント / CodeIgniter 3.1.13 Strangler-Fig PoC のP0受け入れテスト。
#
# 手動の auth-check / auth-check-session 手順を、1つのコマンドで繰り返し実行できるようにする。
# 番号付きチェックと、観測値を含むPASS/FAIL行を出力し、最後に集計する。
#
# このスクリプトには次の制約を組み込んでいる。
#   * podman のみを使用する。このホストには `docker` バイナリがない。
#   * ホストにPHPがない（8.5.4だが mbstring/curl/dom/xml がなく、composer もない）。すべてのPHP処理は
#     `podman exec laravel-front php ...` で実行する。
#   * `set -e` は使わない。チェックが失敗しても実行を中断せず、すべての結果を報告し、EXITトラップで
#     ステートレスモードに戻せるようにする。
#   * Cookie jar と一時ファイルは mktemp -d のディレクトリに置き、リポジトリツリーには作成しない。
set -uo pipefail

REPO_ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
cd -- "$REPO_ROOT" || exit 1

PODMAN=${PODMAN:-podman}
COMPOSE=${COMPOSE:-podman-compose}
# フロントの公開ポートと公開ホストは、podman-compose が実際に公開した値と一致させる必要がある。そのため、
# compose と同じ順序で解決する：エクスポート済み環境変数、compose が展開に使うリポジトリルートの .env、
# それ以外は compose のデフォルト値。そうしないとチェック4/10/15が、スタックで使われていない接続先を検証してしまう。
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
# バックエンドを PROXY_SYNC_MODE=session にしている間だけ0以外にする。チェック14の途中でスクリプトが
# 強制終了または失敗しても、EXITトラップで元に戻すため。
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

# NOTE: legacy-ci3 だけでなく両サービスを対象にする。podman は他のコンテナーから depends_on されている
#       コンテナーの削除を拒否するため、単一サービスだけを再作成すると "has dependent containers" で失敗する。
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

# フロント自身のwelcomeページが200を返すまでポーリングする（回数に上限を設け、無限に待たない）。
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

# バックエンドのApacheが準備できる前でも、フロントは `/` に応答する。そのためプロキシ経由のルートも確認する。
# 未認証の /legacy/orders はどちらの同期モードでも302となり、5xxならバックエンドの起動中と判断する。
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

# $1 のGETステータスコードを取得する。任意の $2 は送信するCookie jar。
code_of() {
	local url=$1 jar=${2:-} code
	if [ -n "$jar" ]; then
		code=$(curl -sS -b "$jar" -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' "$url" 2>/dev/null)
	else
		code=$(curl -sS -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' "$url" 2>/dev/null)
	fi
	printf '%s' "${code:-000}"
}

# フロント経由で alice としてログインする。/login はCSRFトークンではなく CrossOriginGuard で保護されるため、
# Origin と X-Requested-With の両ヘッダーが必須。どちらかがなければPOSTは403になる。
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

# /logout も同じ2つのヘッダーで保護する。
logout() {
	local jar=$1 code
	code=$(curl -sS -b "$jar" -c "$jar" -o /dev/null --max-time "$TIMEOUT" -w '%{http_code}' \
		-X POST \
		-H "Origin: ${BASE_URL}" \
		-H 'X-Requested-With: XMLHttpRequest' \
		"$BASE_URL/logout" 2>/dev/null)
	printf '%s' "${code:-000}"
}

# $1 のCookie jarを使ってフロント経由で保護画面にアクセスする（空引数は未認証）。
orders_body() {
	local jar=${1:-}
	if [ -n "$jar" ]; then
		curl -sS -b "$jar" --max-time "$TIMEOUT" "$BASE_URL/legacy/orders" 2>/dev/null
	else
		curl -sS --max-time "$TIMEOUT" "$BASE_URL/legacy/orders" 2>/dev/null
	fi
}

# フロントコンテナー内でバックエンド偽造プローブを実行し、出力された `status=` をすべて表示する
# （rawcookie はフロント経由とバックエンドへの直接アクセスの2つを出力する）。
probe_status() {
	local out
	out=$("$PODMAN" exec laravel-front php /var/www/html/tests/sign_probe.php "$1" 2>&1)
	printf '%s' "$out" | sed -n 's/^status=\([0-9][0-9]*\)$/\1/p' | paste -sd ',' -
}

# ---------------------------------------------------------------------------
printf 'POC smoke: %s via %s\n' "$BASE_URL" "$COMPOSE" >&2

# 1. 両コンテナーが起動中であること（失敗判定の前に `make up` を1回だけ再試行）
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

# 2. フロントが自身のページを配信すること
front_code=$(code_of "$BASE_URL/")
if [ "$front_code" = "200" ]; then
	pass 2 "GET / on the front is 200" "$front_code"
else
	fail 2 "GET / on the front is 200" "200" "$front_code"
fi

# 3. /legacy/ が実際のCI3へプロキシされること。設計上公開されており、ログイン不要。
welcome=$(curl -sS --max-time "$TIMEOUT" "$BASE_URL/legacy/" 2>/dev/null | grep -c 'Welcome to CodeIgniter')
if [ "$welcome" -ge 1 ]; then
	pass 3 "GET /legacy/ body has 'Welcome to CodeIgniter'" "matches=$welcome"
else
	fail 3 "GET /legacy/ body has 'Welcome to CodeIgniter'" ">=1 match" "matches=$welcome"
fi

# 4. ホストポートを公開するのはフロントのみであること
port_lines=$("$PODMAN" ps --format '{{.Names}} {{.Ports}}' 2>/dev/null)
front_line=$(grep '^laravel-front ' <<<"$port_lines")
legacy_line=$(grep '^legacy-ci3 ' <<<"$port_lines")
if [[ "$legacy_line" == *80/tcp* && "$legacy_line" != *'0.0.0.0:'* && "$front_line" == *"127.0.0.1:${PORT}->80/tcp"* && "$front_line" != *'0.0.0.0:'* ]]; then
	pass 4 "back unpublished, front loopback-only on ${PORT}" "${front_line} | ${legacy_line}"
else
	fail 4 "back has 80/tcp without 0.0.0.0:, front has 127.0.0.1:${PORT}->80/tcp without 0.0.0.0:" \
		"front=127.0.0.1:${PORT}->80/tcp, back=80/tcp only" "${front_line} | ${legacy_line}"
fi

# 5. 配置されたCI3のバージョン
ci_version=$("$PODMAN" exec legacy-ci3 grep -m1 CI_VERSION /var/www/html/system/core/CodeIgniter.php 2>/dev/null)
if [[ "$ci_version" == *3.1.13* ]]; then
	pass 5 "CI_VERSION in the back container" "$ci_version"
else
	fail 5 "CI_VERSION in the back container" "*3.1.13*" "${ci_version:-not found}"
fi

# 6. フロントセッションなしで保護画面にアクセスするとログインページへ転送されること
anon_code=$(code_of "$BASE_URL/legacy/orders")
if [ "$anon_code" = "302" ]; then
	pass 6 "GET /legacy/orders unauthenticated is 302" "$anon_code"
else
	fail 6 "GET /legacy/orders unauthenticated is 302" "302" "$anon_code"
fi

# 7. フロント経由のログインで laravel-session Cookie が設定されること
login_code=$(login "$JAR")
jar_lines=$(grep -c 'laravel-session' "$JAR" 2>/dev/null)
if [ "$login_code" = "302" ] && [ "$jar_lines" -ge 1 ]; then
	pass 7 "POST /login as alice is 302 + laravel-session in jar" "code=$login_code jar_matches=$jar_lines"
else
	fail 7 "POST /login is 302 and jar holds laravel-session" "code=302 jar_matches>=1" "code=$login_code jar_matches=$jar_lines"
fi

# 8. ステートレスモードで署名付きヘッダーからID情報が再構築されること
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

# 9. ステートレスな再導出：再ログインしなくても同じCookie jarで引き続きアクセスできること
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

# 10. X-Forwarded-Host の補正がCI3の base_url に反映されること
base_line=$(grep -oE 'base_url=[^ <]*' <<<"$body" | head -1)
leak=$(grep -c 'legacy-ci3' <<<"$body")
if [ "$base_line" = "base_url=http://${PUBLIC_HOST}/" ] && [ "$leak" -eq 0 ]; then
	pass 10 "CI3 base_url uses the host, no backend hostname leak" "$base_line leak=0"
else
	fail 10 "base_url=http://${PUBLIC_HOST}/ and no 'legacy-ci3' in body" \
		"base_url=http://${PUBLIC_HOST}/ leak=0" "${base_line:-base_url absent} leak=$leak"
fi

# 11. ログアウトによってフロントセッションが実際に終了すること
logout_code=$(logout "$JAR")
after_logout=$(code_of "$BASE_URL/legacy/orders" "$JAR")
if [ "$logout_code" = "302" ] && [ "$after_logout" = "302" ]; then
	pass 11 "logout 302 and protected screen 302 again" "logout=$logout_code after=$after_logout"
else
	fail 11 "logout 302 then protected screen 302" "logout=302 after=302" "logout=$logout_code after=$after_logout"
fi

# 12. バックエンドへの直接アクセスに対する偽造防止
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

# 13. Cookieの透過性：内容を解釈できない ci_session Cookie がフロントを変更されずに通過すること
rawcode=$(probe_status rawcookie)
raw_bad=$(printf '%s' "$rawcode" | tr ',' '\n' | grep -vc '^200$')
if [ -n "$rawcode" ] && [ "$raw_bad" -eq 0 ]; then
	pass 13 "rawcookie probe reaches the back through the front" "statuses=$rawcode"
else
	fail 13 "rawcookie probe all statuses 200" "200 (or 200,200)" "statuses=${rawcode:-no output}"
fi

# 14. セッションモードで往復した後、ステートレスモードに戻すこと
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
	# 生のCI3 IDは40桁の16進数。Laravelで暗号化されたCookieなら、JSONオブジェクトのBase64表現（"eyJ"）で始まる。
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

# 15. Hostヘッダー汚染：フロントはクライアント指定のHostをレガシーアプリへ渡してはならない。レガシー側では
#     X-Forwarded-Host がCI3の base_url() になる。Cookieは -b ではなく明示的な "Cookie:" ヘッダーで送る。
#     curl はリクエストHostに基づいてjarを選ぶため、-b では偽装HostにCookieが送信されず、未認証の302だけで
#     このチェックが誤って成功してしまう。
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

# 16. フロント自身のゲート：/dashboard には front.session が適用されるため、レガシーパスでなくても
#     EnsureFrontSession は未認証アクセスをリダイレクトする必要がある（以前の処理はレガシーマウントだけを
#     照合していたため、/dashboard はID欄が空のまま200を返していた）。未認証時は302かつ Location が /login で
#     終わること、セッションが有効なら200となることの両方を検証し、全アクセスを単に /login へ送るだけの修正を防ぐ。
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
