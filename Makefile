# podman 専用：このホストには docker バイナリがない。必要に応じて `make COMPOSE=<cmd>` で上書きする。
PODMAN  ?= podman
COMPOSE ?= podman-compose

# フロントの公開ポートの参照元を一元化する。エクスポート済みの FRONT_HTTP_PORT、リポジトリルートの
# .env の値（podman-compose は同じファイルから compose.yaml の変数を展開）、それ以外は compose のデフォルト値を使う。
PORT := $(if $(FRONT_HTTP_PORT),$(FRONT_HTTP_PORT),$(shell sed -n 's/^FRONT_HTTP_PORT=//p' .env 2>/dev/null | tail -1))
PORT := $(if $(PORT),$(PORT),8000)
BASE_URL ?= http://localhost:$(PORT)

.PHONY: build up down logs smoke auth-check auth-check-session

# 認証チェック用の curl Cookie jar。リポジトリツリーの外に置く。
JAR ?= /tmp/opencode/jar.txt

build:
	$(COMPOSE) build

# --force-recreate：イメージを再ビルドしても compose は既存コンテナーを維持するため、指定しないと
# 気付かないうちに古いビルドが配信される。
up:
	$(COMPOSE) up -d --build --force-recreate

down:
	$(COMPOSE) down

logs:
	$(COMPOSE) logs

# 受け入れテスト一式：番号付きの16項目で、構成（バックエンドはホストポートを公開しない）、ステートレスな
# プロジェクション・パターン、バックエンドの偽造防止、Host偽装対策、フロント自身の /dashboard ゲート、
# セッションモードでの往復を検証する。tests/smoke.sh はバックエンドを再作成し、必ずステートレスモードに戻す。
smoke:
	@bash tests/smoke.sh

# 認証の垂直スライス、ステートレスモード（プロジェクション・パターン）：A2..A8。
# A3/A6 では意図的にLaravelのCSRFトークンを送らない。これらのルートはCSRF検証から除外され、代わりに
# CrossOriginGuard で保護される。Origin と X-Requested-With ヘッダーでその条件を満たす。
auth-check:
	@echo '--- A2: protected screen with no front session must bounce to the login page ---'
	@curl -sS -o /dev/null -w 'A2 code=%{http_code} redirect=%{redirect_url}\n' $(BASE_URL)/legacy/orders
	@echo '--- A3: log in through the front ---'
	@rm -f $(JAR)
	@curl -sS -c $(JAR) -o /dev/null -w 'A3 code=%{http_code} redirect=%{redirect_url}\n' -X POST $(BASE_URL)/login -H 'Origin: $(BASE_URL)' -H 'X-Requested-With: XMLHttpRequest' -d 'user=alice&password=poc-alice'
	@printf 'A3 laravel-session lines in jar: '; grep -c laravel-session $(JAR)
	@echo '--- A4: proxied protected screen shows the identity rebuilt from signed headers ---'
	@curl -sS -b $(JAR) -o /dev/null -w 'A4 code=%{http_code}\n' $(BASE_URL)/legacy/orders
	@curl -sS -b $(JAR) $(BASE_URL)/legacy/orders | grep -E 'user_id=|username=|role='
	@echo '--- A5: repeat twice, stateless rebuild must stay 200 ---'
	@for i in 1 2; do curl -sS -b $(JAR) -o /dev/null -w "A5 try$$i code=%{http_code}\n" $(BASE_URL)/legacy/orders; done
	@echo '--- A6: log out, then the protected screen must bounce again ---'
	@curl -sS -b $(JAR) -c $(JAR) -o /dev/null -w 'A6 logout code=%{http_code} redirect=%{redirect_url}\n' -X POST $(BASE_URL)/logout -H 'Origin: $(BASE_URL)' -H 'X-Requested-With: XMLHttpRequest'
	@curl -sS -b $(JAR) -o /dev/null -w 'A6 after-logout code=%{http_code} redirect=%{redirect_url}\n' $(BASE_URL)/legacy/orders
	@echo '--- A7: forged signature straight to the back ---'
	@$(PODMAN) exec laravel-front php /var/www/html/tests/sign_probe.php badsig
	@echo '--- A8: replay, tampered role, and no headers at all ---'
	@$(PODMAN) exec laravel-front php /var/www/html/tests/sign_probe.php replay
	@$(PODMAN) exec laravel-front php /var/www/html/tests/sign_probe.php tamperedrole
	@$(PODMAN) exec laravel-front php /var/www/html/tests/sign_probe.php noheaders

# A9：セッションモード。PROXY_SYNC_MODE=session でスタックを再構築し、バックエンドが生の ci_session Cookie を
# 引き続き発行すること、ログアウト時にフロントが引き続きセッションを終了することを確認し、最後に
# ステートレスモードへ戻す。
auth-check-session:
	@$(COMPOSE) down
	@PROXY_SYNC_MODE=session $(COMPOSE) up -d --force-recreate
	@rm -f $(JAR)
	@curl -sS -c $(JAR) -o /dev/null -w 'A9 login code=%{http_code}\n' -X POST $(BASE_URL)/login -H 'Origin: $(BASE_URL)' -H 'X-Requested-With: XMLHttpRequest' -d 'user=alice&password=poc-alice'
	@echo '--- A9: raw Set-Cookie from the back (SameSite must be visible) ---'
	@curl -sS -i -b $(JAR) $(BASE_URL)/legacy/orders | grep -i 'set-cookie'
	@curl -sS -b $(JAR) -o /dev/null -w 'A9 code=%{http_code}\n' $(BASE_URL)/legacy/orders
	@curl -sS -b $(JAR) -c $(JAR) -o /dev/null -w 'A9 logout code=%{http_code} redirect=%{redirect_url}\n' -X POST $(BASE_URL)/logout -H 'Origin: $(BASE_URL)' -H 'X-Requested-With: XMLHttpRequest'
	@curl -sS -b $(JAR) -o /dev/null -w 'A9 after-logout code=%{http_code} redirect=%{redirect_url}\n' $(BASE_URL)/legacy/orders
	@$(PODMAN) exec legacy-ci3 grep -n cookie_samesite /var/www/html/application/config/config.php
	@$(COMPOSE) down
	@$(COMPOSE) up -d --force-recreate
