# podman-only: this host has no docker binary. Override with `make COMPOSE=<cmd>` if needed.
PODMAN  ?= podman
COMPOSE ?= podman-compose

# Single source for the published front port: an exported FRONT_HTTP_PORT wins, else a repo-root
# .env line (podman-compose interpolates compose.yaml from that same file), else the compose default.
PORT := $(if $(FRONT_HTTP_PORT),$(FRONT_HTTP_PORT),$(shell sed -n 's/^FRONT_HTTP_PORT=//p' .env 2>/dev/null | tail -1))
PORT := $(if $(PORT),$(PORT),8000)
BASE_URL ?= http://localhost:$(PORT)

.PHONY: build up down logs smoke auth-check auth-check-session

# curl cookie jar for the auth checks; kept off the repo tree.
JAR ?= /tmp/opencode/jar.txt

build:
	$(COMPOSE) build

# --force-recreate: compose keeps an existing container even when the image was rebuilt,
# which would silently serve the previous build.
up:
	$(COMPOSE) up -d --build --force-recreate

down:
	$(COMPOSE) down

logs:
	$(COMPOSE) logs

# Full acceptance gate: 16 numbered checks covering the topology (the back publishes no host
# port), the stateless projection pattern, the backend forgery guards, the spoofed-Host guard, the
# front's own /dashboard gate, and a session-mode round-trip. tests/smoke.sh recreates the backend
# itself and always restores stateless mode.
smoke:
	@bash tests/smoke.sh

# Auth vertical slice, stateless mode (the projection pattern): A2..A8.
# A3/A6 send no Laravel CSRF token on purpose: those routes are CSRF-exempt and guarded by
# CrossOriginGuard instead, which the Origin/X-Requested-With headers satisfy.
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

# A9: session mode. Rebuilds the stack with PROXY_SYNC_MODE=session, proves the back still emits a
# raw ci_session cookie and that the front still ends the session on logout, then restores
# stateless mode.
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
