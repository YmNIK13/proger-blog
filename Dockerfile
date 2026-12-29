# syntax=docker/dockerfile:1

# Every base image is pinned by tag *and* digest: the tag documents the version
# and lets Dependabot propose updates, the digest makes the build reproducible.

# ---------------------------------------------------------------------------
# Local development only. Never deployed.
# ---------------------------------------------------------------------------
FROM ymnik13/lara-php:8.5-dev@sha256:8573bb39acd849e21cfdaf596a05e8bceac62d0a5d93f6944a66898cd5f2b59d AS development

WORKDIR /app

RUN install-php-extensions \
    exif \
    gd \
    mysqli \
    pdo_mysql


# ---------------------------------------------------------------------------
# PHP dependencies: WordPress core, plugins, libraries. Versions come only from
# composer.lock, never from the host checkout (see .dockerignore).
# ---------------------------------------------------------------------------
FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS vendor

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --prefer-dist \
        --no-interaction \
        --no-progress \
        --optimize-autoloader \
    && composer audit --locked --no-dev


# ---------------------------------------------------------------------------
# Translations. Only passive data (.mo / .json) is kept: the .l10n.php variants
# are executable PHP that no lockfile covers. Missing packs do not fail a build.
# ---------------------------------------------------------------------------
FROM vendor AS languages

ARG WP_LOCALES="uk"

COPY docker/fetch-languages.sh /usr/local/bin/fetch-languages
RUN sh /usr/local/bin/fetch-languages /languages "$WP_LOCALES"


# ---------------------------------------------------------------------------
# Theme assets
# ---------------------------------------------------------------------------
FROM node:24.24.0-trixie-slim@sha256:fc3d17e5f2086c620cceb5410af6a7b1e44e6e3079865fbd991101784c896fe6 AS assets

WORKDIR /theme

COPY web/app/themes/proger-blog/package.json web/app/themes/proger-blog/package-lock.json web/app/themes/proger-blog/.npmrc ./
RUN npm ci --ignore-scripts --no-audit

COPY web/app/themes/proger-blog ./
RUN npm run build


# ---------------------------------------------------------------------------
# PHP extensions are compiled in a throw-away stage: no compiler at runtime.
# ---------------------------------------------------------------------------
FROM php:8.4.29-fpm-trixie@sha256:5361cdab417e1b2b01e23634a5e093b12ad3a8c1fbcac4ee9e0e954fad2ba5d7 AS php-extensions

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libicu-dev libjpeg62-turbo-dev libpng-dev libwebp-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" exif gd intl mysqli; \
    php -m | grep -qi 'opcache' || docker-php-ext-install opcache


# ---------------------------------------------------------------------------
# Production PHP-FPM
# ---------------------------------------------------------------------------
FROM php:8.4.29-fpm-trixie@sha256:5361cdab417e1b2b01e23634a5e093b12ad3a8c1fbcac4ee9e0e954fad2ba5d7 AS production

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libicu76 libjpeg62-turbo libpng16-16t64 libwebp7; \
    # The upstream image keeps a compiler for building extensions.
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false $PHPIZE_DEPS; \
    rm -rf /var/lib/apt/lists/* /usr/local/etc/php-fpm.d/*

COPY --from=php-extensions /usr/local/lib/php/extensions /usr/local/lib/php/extensions
COPY --from=php-extensions /usr/local/etc/php/conf.d /usr/local/etc/php/conf.d
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-proger.ini
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY --chmod=0555 docker/entrypoint.sh /usr/local/bin/proger-entrypoint

WORKDIR /app

# Nothing below is ever chown-ed to www-data: the PHP process can read the
# application but cannot change core, plugins, theme or configuration.
COPY --from=vendor /app/vendor ./vendor
COPY --from=vendor /app/web ./web
COPY composer.json composer.lock wp-cli.yml ./
COPY config ./config
COPY web/index.php web/wp-config.php ./web/
COPY web/app ./web/app
COPY --from=languages /languages ./web/app/languages
COPY --from=assets /theme/build ./web/app/themes/proger-blog/build

RUN set -eux; \
    test -s web/app/mu-plugins/proger-security.php; \
    test -s web/app/mu-plugins/two-factor/two-factor.php; \
    test -s web/app/mu-plugins/bedrock-autoloader.php; \
    # Theme sources and build tooling are not needed at runtime.
    ( cd web/app/themes/proger-blog && rm -rf src scripts package.json package-lock.json ./*.config.js ); \
    # The WP Super Cache drop-in and its settings are PHP files that the plugin
    # normally rewrites at runtime. Here they are immutable build artifacts.
    cp web/app/plugins/wp-super-cache/advanced-cache.php web/app/advanced-cache.php; \
    cp config/wp-super-cache/wp-cache-config.php web/app/wp-cache-config.php; \
    chown -R root:root /app; \
    chmod -R u=rwX,go=rX /app; \
    find . -type f ! -name integrity.sha256 -print0 | sort -z | xargs -0 sha256sum > integrity.sha256; \
    # The only two directories PHP may write to. Both are mounted as volumes and
    # Nginx never executes anything from them.
    install -d -o www-data -g www-data -m 0755 web/app/uploads web/app/cache; \
    php -l web/app/wp-cache-config.php; \
    php -r 'foreach (["curl", "dom", "exif", "fileinfo", "gd", "intl", "mbstring", "mysqli", "openssl", "Zend OPcache"] as $e) { extension_loaded($e) || exit("missing extension: $e\n"); }' | grep . && exit 1; \
    php-fpm -t

USER www-data

ENTRYPOINT ["proger-entrypoint"]
CMD ["php-fpm"]


# ---------------------------------------------------------------------------
# Administration image (WP-CLI, content recovery). Started on demand only, so
# the web-facing container ships without WP-CLI.
# ---------------------------------------------------------------------------
FROM production AS cli

USER root

ARG WP_CLI_VERSION=3.0.1
ARG WP_CLI_SHA256=9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161

ADD --chmod=0555 --checksum=sha256:${WP_CLI_SHA256} \
    https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar \
    /usr/local/bin/wp
COPY docker/php/cli.ini /usr/local/etc/php/conf.d/zzz-cli.ini
COPY tools/content-recovery /app/tools/content-recovery
ENV WP_CLI_CACHE_DIR=/tmp/wp-cli
COPY --chmod=0555 docker/verify-runtime.sh /usr/local/bin/proger-verify

USER www-data

CMD ["wp", "--info"]


# ---------------------------------------------------------------------------
# Document root for Nginx. PHP files are emptied: Nginx needs them only to exist
# (try_files), so even a misconfiguration cannot disclose source code.
# ---------------------------------------------------------------------------
FROM production AS web-root

USER root
RUN set -eux; \
    find /app/web -type f -name '*.php' -exec truncate -s 0 {} +; \
    find /app/web -type f \( -name '*.md' -o -name '*.txt' -o -name '*.dist' -o -name 'composer.*' -o -name 'package*.json' \) -delete


# ---------------------------------------------------------------------------
# Production Nginx (unprivileged, listens on 8080)
# ---------------------------------------------------------------------------
FROM nginx:1.30.9-alpine@sha256:83cc137be6094da4a311e2882a048eb15d463ff06250f4c05dd611d27468bdce AS nginx-production

RUN rm -rf /etc/nginx/conf.d /usr/share/nginx/html
COPY docker/nginx/ /etc/nginx/
COPY --from=web-root /app/web /app/web

USER nginx

EXPOSE 8080
ENTRYPOINT []
CMD ["nginx", "-g", "daemon off;"]
