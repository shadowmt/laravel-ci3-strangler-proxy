# Laravel 12 thin reverse proxy — the "front" of the strangler-fig PoC.
# The framework, vendor tree and APP_KEY are all produced inside the image and baked into it
# (make build), so nothing is bind-mounted: this repo lives on a Windows drive (/mnt/c/...)
# where bind mounts give Apache wrong ownership and unusable I/O.

# Stage 1: build the Laravel 12 skeleton + vendor tree with composer.
# The host PHP (8.5.4) lacks mbstring/curl/dom/xml, so composer must never run on the host.
FROM docker.io/library/composer:2 AS builder
WORKDIR /app
RUN composer create-project --prefer-dist laravel/laravel /app "^12.0" --no-interaction --no-progress

# P0 source overrides on top of the stock skeleton, plus the auth vertical slice.
COPY routes/web.php /app/routes/web.php
COPY bootstrap/app.php /app/bootstrap/app.php
COPY config/auth_poc.php /app/config/auth_poc.php
COPY app/Http/Controllers/LegacyProxyController.php /app/app/Http/Controllers/LegacyProxyController.php
COPY app/Http/Controllers/AuthController.php /app/app/Http/Controllers/AuthController.php
COPY app/Http/Middleware/EnsureFrontSession.php /app/app/Http/Middleware/EnsureFrontSession.php
COPY app/Http/Middleware/CrossOriginGuard.php /app/app/Http/Middleware/CrossOriginGuard.php
COPY resources/views/auth/login.blade.php /app/resources/views/auth/login.blade.php
COPY resources/views/auth/dashboard.blade.php /app/resources/views/auth/dashboard.blade.php
# Vendored so the acceptance suite can run it inside the image: php /var/www/html/tests/sign_probe.php
COPY tests/sign_probe.php /app/tests/sign_probe.php

# Stage 2: runtime.
FROM docker.io/library/php:8.4-apache AS runtime

# No docker-php-ext-install line: composer resolved the Laravel 12 skeleton without complaining,
# because php:8.x-apache already ships mbstring, curl, dom, xml, tokenizer, openssl, fileinfo and PDO.
RUN set -eux; \
    a2enmod rewrite; \
    sed -ri -e 's!^([[:space:]]*DocumentRoot[[:space:]]+).+!\1/var/www/html/public!' /etc/apache2/sites-available/000-default.conf; \
    { \
      echo '<Directory /var/www/html/public>'; \
      echo '    Options -Indexes +FollowSymLinks'; \
      echo '    AllowOverride All'; \
      echo '    Require all granted'; \
      echo '</Directory>'; \
    } > /etc/apache2/conf-available/laravel-poc.conf; \
    a2enconf laravel-poc

COPY --from=builder /app /var/www/html
WORKDIR /var/www/html

# The skeleton's own public/.htaccess ("Redirect Trailing Slashes If Not A Folder") 301-redirects
# every trailing slash that is not a directory, which swallows /legacy/ before Laravel ever routes
# it. The proxy prefix is exempted so the mounted legacy app keeps its own slash semantics.
RUN set -eux; \
    sed -ri "/RewriteRule . %1 \[L,R=301\]/iRewriteCond %{REQUEST_URI} !^/legacy" /var/www/html/public/.htaccess; \
    grep -n -B3 "RewriteRule . %1 \[L,R=301\]" /var/www/html/public/.htaccess

# storage/ and bootstrap/cache/ must be writable by www-data (Apache's user) inside the image.
RUN set -eux; \
    cp .env.example .env; \
    chown -R www-data:www-data storage bootstrap/cache; \
    find storage bootstrap/cache -type d -exec chmod 775 {} +; \
    php artisan key:generate --force --no-interaction; \
    php artisan --version; \
    ls -ld storage/framework/sessions bootstrap/cache .env

EXPOSE 80
