# CodeIgniter 3.1.13（Strangler-Fig PoC の「バックエンド」）。
# PHP 8.1を意図的に使用する。CI3 3.1.13 はPHP 8.1との互換性を宣言しており、8.2以降はサポートしていない。
FROM docker.io/library/php:8.1-apache

# URLで index.php を省略できるようにする（後でコピーする .htaccess が index.php/<uri> にリライトする）。
RUN a2enmod rewrite

# CodeIgniter 3.1.13 はビルド時に配置し、リポジトリには含めない。
# podman/buildah のリモートURLに対する ADD はアーカイブを自動展開しないため、tarを明示的に展開する。
# 3.1.13 のGitHubアーカイブに含まれるのは application/、system/、index.php、license.txt のみ。
# user_guide/ はそのリポジトリでエクスポート対象外（CodeIgniterはマニュアルを別管理）なので、移動対象はない。
ADD https://github.com/bcit-ci/CodeIgniter/archive/refs/tags/3.1.13.tar.gz /tmp/ci3/

RUN set -eux; \
    tar -xzf /tmp/ci3/3.1.13.tar.gz -C /tmp/ci3; \
    mkdir -p /var/www/html; \
    mv /tmp/ci3/CodeIgniter-3.1.13/application /tmp/ci3/CodeIgniter-3.1.13/system \
       /tmp/ci3/CodeIgniter-3.1.13/index.php /tmp/ci3/CodeIgniter-3.1.13/license.txt /var/www/html/; \
    rm -rf /tmp/ci3; \
    test -f /var/www/html/system/core/CodeIgniter.php

# 配置したスケルトンに認証スライスを重ねる。
# CI3のパスに関する注意：フックの定義は system/core/Hooks.php により application/config/hooks.php から読み込まれる。
# 定義内の filepath/filename の組み合わせで application/libraries/Proxy_auth.php が読み込まれる。
# application/hooks.php にフックファイルを置いても（ありそうな配置だが）読み込まれない。
COPY config/hooks.php       /var/www/html/application/config/hooks.php
COPY libraries/Proxy_auth.php /var/www/html/application/libraries/Proxy_auth.php
COPY core/MY_Controller.php /var/www/html/application/core/MY_Controller.php
COPY controllers/Welcome.php  /var/www/html/application/controllers/Welcome.php
COPY controllers/Orders.php   /var/www/html/application/controllers/Orders.php
COPY views/orders.php         /var/www/html/application/views/orders.php
COPY forwarded_host.php       /var/www/html/forwarded_host.php

# 設定とエントリーポイントの修正はここで sed により適用し、リポジトリにはCodeIgniterのコピーを残さない（要件）：
#   index_page -> ''  ：URLで index.php を省略可能にする（a2enmod rewrite と下記 .htaccess を併用）
#   enable_hooks -> TRUE ：無効だと Proxy_auth のフックが実行されず、MY_Controller の画面がすべて未認証で表示される。
#     下記で有効化を検証し、設定を単に信頼するだけにしない。
#   encryption_key -> PoC固定値 ：CI3のCookie/暗号化ヘルパーに必要。認証用シークレットではない
#     （認証用は PROXY_SHARED_SECRET で、下記のApache設定により渡す）。
#   sess_save_path -> /var/www/html/application/cache、sess_driver はCI3標準の 'files' のまま
#     （意図的な差異：CI 3.1.13 に 'cookies' セッションドライバーは存在しない。
#      system/libraries/Session/drivers/ にあるのは database|files|memcached|redis のみで、CI_Session は
#      "Session: Configured driver 'cookies' was not found." で停止する。したがって要求されたドライバーはこの版にはなく、
#      files ドライバーを使うことで検査可能な実際の ci_session Cookie を維持する）。
#   base_url は '' のまま：3.1.13 は SERVER_ADDR（プライベートコンテナーアドレス）から自動検出するため、
#     Proxy_auth::adopt_base_url の pre_system フックが X-Forwarded-Host を使ってリクエストごとに書き換える。
#   index.php：フレームワークのロード前に forwarded_host.php を require する（HTTP_HOST <- X-Forwarded-Host）。
#   cookie_samesite/sess_samesite はここでは検証のみ：3.1.13 には標準で 'Lax' が設定済み。
RUN set -eux; \
    sed -ri \
      -e "s!index_page.] = .index[.]php.;!index_page'] = '';!" \
      -e "s!sess_save_path.] = NULL!sess_save_path'] = '/var/www/html/application/cache'!" \
      -e "s!enable_hooks.] = FALSE;!enable_hooks'] = TRUE;!" \
      -e "s!encryption_key.] = .*!encryption_key'] = 'poc-ci3-encryption-key-change-me';!" \
      /var/www/html/application/config/config.php; \
    grep -n "base_url.] = ''" /var/www/html/application/config/config.php; \
    grep -n "index_page.] = ''" /var/www/html/application/config/config.php; \
    grep -n "sess_driver.] = 'files'" /var/www/html/application/config/config.php; \
    grep -n "sess_save_path.] = '/var/www/html/application/cache'" /var/www/html/application/config/config.php; \
    grep -n "sess_cookie_name.] = 'ci_session'" /var/www/html/application/config/config.php; \
    grep -n "enable_hooks.] = TRUE" /var/www/html/application/config/config.php; \
    grep -n "sess_samesite.] = 'Lax'" /var/www/html/application/config/config.php; \
    grep -n "cookie_samesite.].*= .Lax." /var/www/html/application/config/config.php; \
    php -r "\$f='/var/www/html/index.php'; \$s=file_get_contents(\$f); \$needle=\"require_once BASEPATH.\x27core/CodeIgniter.php\x27;\"; \$ins=\"require_once __DIR__.\x27/forwarded_host.php\x27;\"; if (strpos(\$s, \$needle) === FALSE) { fwrite(STDERR, \"index.php: CodeIgniter require anchor not found\n\"); exit(1); } file_put_contents(\$f, str_replace(\$needle, \$ins.PHP_EOL.\$needle, \$s));"; \
    php -l /var/www/html/index.php; \
    grep -n "forwarded_host.php" /var/www/html/index.php

# Apache：DocumentRoot は配置したドキュメントルート（/var/www/html）とし、.htaccess を有効にする。
COPY .htaccess /var/www/html/.htaccess
RUN set -eux; \
    { \
      echo '<Directory /var/www/html>'; \
      echo '    Options -Indexes +FollowSymLinks'; \
      echo '    AllowOverride All'; \
      echo '    Require all granted'; \
      echo '    PassEnv PROXY_SHARED_SECRET'; \
      echo '    PassEnv PROXY_SYNC_MODE'; \
      echo '</Directory>'; \
    } > /etc/apache2/conf-available/legacy-ci3.conf; \
    a2enconf legacy-ci3; \
    chown -R www-data:www-data /var/www/html; \
    find /var/www/html -type d -exec chmod 755 {} \;; \
    chmod 775 /var/www/html/application/cache /var/www/html/application/logs; \
    php -v
