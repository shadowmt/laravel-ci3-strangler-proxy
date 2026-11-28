# Laravel 12 の薄いリバースプロキシ -- Strangler-Fig PoC の「フロント」。
# フレームワーク、vendor ツリー、APP_KEY はすべてイメージ内で生成して組み込む（make build）。このリポジトリは
# Windowsドライブ（/mnt/c/...）上にあり、bind mount ではApacheの所有権が不正になり、I/Oも実用にならないため、
# bind mount は使用しない。

# Stage 1：composer でLaravel 12のスケルトンとvendorツリーを構築する。
# ホストのPHP（8.5.4）には mbstring/curl/dom/xml がないため、ホスト上でcomposerを実行してはならない。
FROM docker.io/library/composer:2 AS builder
WORKDIR /app
RUN composer create-project --prefer-dist laravel/laravel /app "^12.0" --no-interaction --no-progress

# 標準スケルトンにP0のソースを上書きし、認証の垂直スライスを追加する。
COPY routes/web.php /app/routes/web.php
COPY bootstrap/app.php /app/bootstrap/app.php
COPY config/auth_poc.php /app/config/auth_poc.php
COPY app/Http/Controllers/LegacyProxyController.php /app/app/Http/Controllers/LegacyProxyController.php
COPY app/Http/Controllers/AuthController.php /app/app/Http/Controllers/AuthController.php
COPY app/Http/Middleware/EnsureFrontSession.php /app/app/Http/Middleware/EnsureFrontSession.php
COPY app/Http/Middleware/CrossOriginGuard.php /app/app/Http/Middleware/CrossOriginGuard.php
COPY resources/views/auth/login.blade.php /app/resources/views/auth/login.blade.php
COPY resources/views/auth/dashboard.blade.php /app/resources/views/auth/dashboard.blade.php
# イメージ内で受け入れテストを実行できるよう同梱する：php /var/www/html/tests/sign_probe.php
COPY tests/sign_probe.php /app/tests/sign_probe.php

# Stage 2: runtime.
FROM docker.io/library/php:8.4-apache AS runtime

# docker-php-ext-install は不要。php:8.x-apache には mbstring、curl、dom、xml、tokenizer、openssl、
# fileinfo、PDO がすでに含まれているため、composer はLaravel 12のスケルトンを問題なく解決できた。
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

# スケルトン標準の public/.htaccess にある "Redirect Trailing Slashes If Not A Folder" は、ディレクトリでない
# 末尾スラッシュ付きURLをすべて301リダイレクトする。そのためLaravelのルーティング前に /legacy/ も処理されてしまう。
# レガシーアプリ固有の末尾スラッシュ動作を維持するため、プロキシプレフィックスを除外する。
RUN set -eux; \
    sed -ri "/RewriteRule . %1 \[L,R=301\]/iRewriteCond %{REQUEST_URI} !^/legacy" /var/www/html/public/.htaccess; \
    grep -n -B3 "RewriteRule . %1 \[L,R=301\]" /var/www/html/public/.htaccess

# イメージ内で storage/ と bootstrap/cache/ を www-data（Apacheの実行ユーザー）が書き込める必要がある。
RUN set -eux; \
    cp .env.example .env; \
    chown -R www-data:www-data storage bootstrap/cache; \
    find storage bootstrap/cache -type d -exec chmod 775 {} +; \
    php artisan key:generate --force --no-interaction; \
    php artisan --version; \
    ls -ld storage/framework/sessions bootstrap/cache .env

EXPOSE 80
