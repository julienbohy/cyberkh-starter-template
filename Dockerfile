#syntax=docker/dockerfile:1

# The image of the application: FrankenPHP (Caddy and PHP) serves it, in dev and in prod.
# The Caddyfile is the one of the base image, configured by environment variables:
# https://frankenphp.dev/docs/docker/ and https://frankenphp.dev/docs/config/

# Pinned to the digest of its multi-arch index (amd64, arm64...): a rebuild takes the same base.
FROM dunglas/frankenphp:1.14.0-php8.5.13-trixie@sha256:b8e0919047838ea32771ef573d74df9a9128de1e908a999366e26c11bc6e7ba4 AS frankenphp_upstream

# What dev and prod share.
FROM frankenphp_upstream AS frankenphp_base

WORKDIR /app

RUN apt-get update && apt-get install -y --no-install-recommends \
        file \
        git \
        unzip \
    && rm -rf /var/lib/apt/lists/*

RUN set -eux; \
    install-php-extensions \
        @composer \
        apcu \
        gd \
        intl \
        opcache \
        pdo_pgsql \
        zip \
    ;

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

# The Mercure hub built into FrankenPHP (config/packages/mercure.yaml): the commented-out mercure
# block of the base image's Caddyfile, uncommented, keyed by the MERCURE_* variables of compose.yaml.
# Without "anonymous", as every topic is private, nor "subscriptions", whose API would list the
# subscribers. The "Uncomment..." comment above the block is reworded, as it no longer applies.
# The greps fail the build if a new base image changes the block (an "if", as "set -e" ignores "!").
RUN set -eux; \
    sed -i -e '/^\t#mercure {$/,/^\t#}$/{/anonymous\|subscriptions\|Allow anonymous subscribers\|Enable the subscription API/d;s/^\t#/\t/}' \
        -e 's/^\t# Uncomment the following lines to enable Mercure and Vulcain modules$/\t# Mercure hub, enabled by the Dockerfile (Vulcain stays off)/' /etc/frankenphp/Caddyfile; \
    grep -qP '^\tmercure \{' /etc/frankenphp/Caddyfile; \
    if grep -qP '^\t\t(anonymous|subscriptions)' /etc/frankenphp/Caddyfile; then exit 1; fi

COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/conf.d/
COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint

ENTRYPOINT ["docker-entrypoint"]
# Given again: a new ENTRYPOINT clears the CMD of the base image.
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]

HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1

# The image of the development: the code comes from the bind-mounted checkout.
FROM frankenphp_base AS frankenphp_dev

# The cache and the logs of the container are its own: the checkout is bind-mounted over /app.
VOLUME /app/var/

ENV APP_ENV=dev
# Enabled from .env.local, with XDEBUG_MODE=debug.
ENV XDEBUG_MODE=off

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

RUN set -eux; \
    install-php-extensions \
        xdebug \
    ;

COPY --link frankenphp/conf.d/20-app.dev.ini $PHP_INI_DIR/conf.d/

# The image of the production: the code, the dependencies and the assets are in it.
# It runs as the user app (uid and gid 10001), on a read-only file system (Kubernetes
# readOnlyRootFilesystem) where only these directories are written, empty at start:
#   /app/var   the runtime cache (var/cache), the cache.app pools (var/share), the local storage
#   /data      the data of Caddy (XDG_DATA_HOME), /config its configuration (XDG_CONFIG_HOME)
#   /tmp       the uploads and the temporary files of PHP
FROM frankenphp_base AS frankenphp_prod

ENV APP_ENV=prod
# The compiled container, the routes and the other build artifacts: warmed in the image, outside
# /app/var, so that an empty /app/var keeps them (the kernel adds /prod).
ENV APP_BUILD_DIR=/app/build
# Plain HTTP on 8080, an unprivileged port: TLS ends before (Traefik, Cloudflare).
# compose.yaml gives its own SERVER_NAME, for the HTTPS of Caddy.
ENV SERVER_NAME=:8080
# Every request goes through the long-running kernel of public/index.php (symfony/runtime).
ENV FRANKENPHP_CONFIG="worker ./public/index.php"
ENV FRANKENPHP_WORKER=1

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/conf.d/

# The dependencies first, so that a change of the code does not install them again.
COPY --link composer.* symfony.* ./
RUN set -eux; \
    composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

COPY --link . ./
RUN rm -Rf frankenphp/

RUN set -eux; \
    mkdir -p var/cache var/log; \
    composer dump-autoload --classmap-authoritative --no-dev; \
    composer dump-env prod; \
    composer run-script --no-dev post-install-cmd; \
    php bin/console tailwind:build --minify; \
    php bin/console asset-map:compile; \
    chmod +x bin/console; \
    sync

# The user of the application. Numeric in USER, so that Kubernetes can check runAsNonRoot.
# The code stays owned by root, read-only for the application; only the directories written at
# runtime are its own, so that a new Docker volume mounted there (compose.prod.yaml) is too.
# The file capability of FrankenPHP (cap_net_bind_service) is removed: without it in its bounding
# set (Kubernetes "drop: [ALL]", Docker --cap-drop ALL), the kernel refuses to execute the binary.
# Docker lets any user bind the ports under 1024 (ip_unprivileged_port_start=0).
RUN set -eux; \
    groupadd --system --gid 10001 app; \
    useradd --system --uid 10001 --gid 10001 --home-dir /nonexistent --no-create-home --shell /usr/sbin/nologin app; \
    setcap -r /usr/local/bin/frankenphp; \
    mkdir -p var/storage; \
    chown -R 10001:10001 var /data /config

USER 10001:10001

EXPOSE 8080
