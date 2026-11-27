# CodeIgniter 3.1.13 (the "back" of the strangler-fig PoC).
# PHP 8.1 is deliberate: CI3 3.1.13 declares PHP 8.1 compatibility and NO support for 8.2+.
FROM docker.io/library/php:8.1-apache

# Make index.php optional in URLs (the .htaccess copied below rewrites to index.php/<uri>).
RUN a2enmod rewrite

# Vendor CodeIgniter 3.1.13 at build time, never into the repo.
# podman/buildah ADD of a remote URL does NOT auto-extract archives, so the tar is unpacked explicitly.
# The 3.1.13 GitHub archive ships application/, system/, index.php and license.txt only: user_guide/
# is export-ignored in that repo (CodeIgniter keeps the manual separately), so there is nothing to move.
ADD https://github.com/bcit-ci/CodeIgniter/archive/refs/tags/3.1.13.tar.gz /tmp/ci3/

RUN set -eux; \
    tar -xzf /tmp/ci3/3.1.13.tar.gz -C /tmp/ci3; \
    mkdir -p /var/www/html; \
    mv /tmp/ci3/CodeIgniter-3.1.13/application /tmp/ci3/CodeIgniter-3.1.13/system \
       /tmp/ci3/CodeIgniter-3.1.13/index.php /tmp/ci3/CodeIgniter-3.1.13/license.txt /var/www/html/; \
    rm -rf /tmp/ci3; \
    test -f /var/www/html/system/core/CodeIgniter.php

# The auth slice, laid over the vendored skeleton.
# CI3 path note: hook DEFINITIONS are read from application/config/hooks.php by system/core/Hooks.php;
# the filepath/filename pair inside them then loads application/libraries/Proxy_auth.php.
# A hooks file at application/hooks.php (a plausible guess) is never read.
COPY config/hooks.php       /var/www/html/application/config/hooks.php
COPY libraries/Proxy_auth.php /var/www/html/application/libraries/Proxy_auth.php
COPY core/MY_Controller.php /var/www/html/application/core/MY_Controller.php
COPY controllers/Welcome.php  /var/www/html/application/controllers/Welcome.php
COPY controllers/Orders.php   /var/www/html/application/controllers/Orders.php
COPY views/orders.php         /var/www/html/application/views/orders.php
COPY forwarded_host.php       /var/www/html/forwarded_host.php

# Config + entry-point patch, applied with sed here so the repo keeps no CodeIgniter copy (as required):
#   index_page -> ''  : index.php optional in URLs (pairs with a2enmod rewrite + the .htaccess below)
#   enable_hooks -> TRUE : without it the Proxy_auth hooks never run, so every MY_Controller screen
#     would be served unauthenticated -- asserted below rather than trusted.
#   encryption_key -> fixed PoC value : CI3 needs it for its cookie/encryption helpers; it is NOT the
#     auth secret (that is PROXY_SHARED_SECRET, passed through by Apache below).
#   sess_save_path -> /var/www/html/application/cache, sess_driver LEFT at CI3's default 'files'
#     (DEVIATION, deliberate: CI 3.1.13 has no 'cookies' session driver.
#      system/libraries/Session/drivers/ ships database|files|memcached|redis only, and CI_Session
#      aborts with "Session: Configured driver 'cookies' was not found." So the requested driver does
#      not exist in this version; the files driver keeps a real ci_session cookie to inspect.)
#   base_url left at '' : the Proxy_auth::adopt_base_url pre_system hook rewrites it per request from
#     X-Forwarded-Host, because 3.1.13 auto-detects from SERVER_ADDR (the private container address).
#   index.php : require forwarded_host.php before the framework loads (HTTP_HOST <- X-Forwarded-Host)
#   cookie_samesite/sess_samesite are only asserted here: 3.1.13 already ships them as 'Lax'.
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

# Apache: DocumentRoot is the vendored docroot (/var/www/html) and .htaccess must be honoured.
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
