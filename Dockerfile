# -----------------------------------------------------
# NODE - BUILDER
# -----------------------------------------------------
FROM neunerlei/node-nginx:25 AS node_builder

# Install dependencies first so source changes do not invalidate npm ci.
COPY --chown=www-data:www-data package.json package-lock.json ./

# node_builder runs as www-data (UID 33); the cache mount must match that
# ownership or npm cannot create its cache files.
RUN --mount=type=cache,id=npm-cache-www-data,target=/tmp/npm-cache,uid=33,gid=33,sharing=locked \
    npm ci --cache /tmp/npm-cache --no-audit --no-fund

# Add only the inputs the frontend build needs. This keeps PHP/backend-only
# changes from invalidating the Vite build layer. Extend this list if the
# frontend starts importing new top-level files.
COPY --chown=www-data:www-data resources/js ./resources/js
COPY --chown=www-data:www-data resources/css ./resources/css
COPY --chown=www-data:www-data .vite ./.vite
COPY --chown=www-data:www-data .svelte ./.svelte
COPY --chown=www-data:www-data vite.config.ts svelte.config.js postcss.config.js tsconfig.json ./

RUN npm run build

# =====================================================
# APP service
# =====================================================
# APP - ROOT
# -----------------------------------------------------
FROM neunerlei/php-nginx:8.3@sha256:fa4d98d41af1ff9e745278164eaa82f4f632c0c55f3f0fc1903fa3c80b1c18ba AS app_root
LABEL org.opencontainers.image.authors="Blablador Team"
LABEL org.opencontainers.image.description="The Blablador application image"

RUN --mount=type=cache,id=apt-cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,id=apt-lib,target=/var/lib/apt,sharing=locked\
    --mount=type=bind,from=mlocati/php-extension-installer:2,source=/usr/bin/install-php-extensions,target=/usr/local/bin/install-php-extensions \
    install-php-extensions \
        ldap

RUN --mount=type=cache,id=apt-cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,id=apt-lib,target=/var/lib/apt,sharing=locked \
    apt-get update && apt-get install -y --no-install-recommends \
        ghostscript \
        imagemagick \
        librsvg2-bin

# -----------------------------------------------------
# APP - DEV
# -----------------------------------------------------
FROM app_root AS app_dev

# Install mhsendmail (Mailhog sendmail)
RUN curl --fail --silent --location --output /tmp/mhsendmail https://github.com/mailhog/mhsendmail/releases/download/v0.2.0/mhsendmail_linux_amd64 \
    && chmod +x /tmp/mhsendmail \
    && mv /tmp/mhsendmail /usr/bin/mhsendmail

# Add utilities for dev
RUN --mount=type=cache,id=apt-cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,id=apt-lib,target=/var/lib/apt,sharing=locked \
    apt-get update && apt-get upgrade -y && apt-get install -y \
        tmux \
    && pecl install xdebug-3.5.0 \
    && docker-php-ext-enable xdebug

# Install dev.command.sh
COPY --chmod=755 --chown=www-data:www-data docker/app/dev.command.sh /usr/bin/dev.command.sh

# -----------------------------------------------------
# APP - PROD
# -----------------------------------------------------
FROM app_root AS app_prod

# Install the composer dependencies, without running any scripts, this allows us to install the dependencies
# in a single layer and caching them even if the source files are changed
COPY --chown=www-data:www-data ./composer.json ./composer.json
COPY --chown=www-data:www-data ./composer.lock ./composer.lock

# Install the composer dependencies, without running any scripts, this allows us to install the dependencies
# in a single layer and caching them even if the source files are changed
# However, since the "laravel-backup" package is not really well suited for a docker container environment,
# we drop it from the lockfile before installing. This way we can keep it in the "composer.json" for on-host
# installations, but it won't be included in the final image.

# Composer also runs as www-data here, so the cache mount must be owned by UID 33.
# GitHub occasionally drops package downloads with an OpenSSL EOF; retry so a
# single flaky connection does not fail the image build.
# Plugins are disabled during the dependency install because composer-include-files
# hooks post-install-cmd and expects autoload files that --no-autoloader skips here.
# The later `composer dump-autoload` runs the plugin after autoload files exist.
RUN --mount=type=cache,id=composer-cache-www-data,target=/tmp/composer-cache,uid=33,gid=33,sharing=locked \
    export COMPOSER_CACHE_DIR=/tmp/composer-cache COMPOSER_MAX_PARALLEL_HTTP=4 \
    && composer remove --no-install --no-audit --no-progress --no-interaction --verbose --no-scripts --no-plugins spatie/laravel-backup \
    && for attempt in 1 2 3; do \
         echo "Composer install attempt ${attempt}"; \
         composer install --no-dev --no-scripts --no-plugins --no-progress --no-interaction --verbose --no-autoloader && break; \
         if [ "${attempt}" = "3" ]; then exit 1; fi; \
         sleep 5; \
       done

# Container entrypoint/config files do not affect Composer, so copy them after
# the dependency layer to avoid invalidating it when they change.
COPY --chown=www-data:www-data docker/app /container/custom

# Add the app sources
COPY --chown=www-data:www-data . .
COPY --from=node_builder --chown=www-data:www-data /var/www/html/public/build /var/www/html/public/build

# Dump the autoload file and run the matching scripts, after all the project files are in the image
# Laravel commands require some directories to be writeable by the web server user, so we need to create them and set the permissions before running the composer scripts
# however we remove them directly afterwards, to not have them in the final image.
RUN mkdir -p /var/www/html/storage/framework/cache && chown www-data:www-data /var/www/html/storage/framework/cache \
    && mkdir -p /var/www/html/storage/framework/sessions && chown www-data:www-data /var/www/html/storage/framework/sessions \
    && mkdir -p /var/www/html/storage/framework/views && chown www-data:www-data /var/www/html/storage/framework/views \
    && mkdir -p /var/www/html/storage/logs && chown www-data:www-data /var/www/html/storage/logs \
    && mkdir -p /var/www/html/storage/app/public && chown www-data:www-data /var/www/html/storage/app/public \
    && composer dump-autoload --no-dev --optimize --no-interaction --verbose --no-cache \
    && rm -rf /var/www/html/storage \
    && mkdir -p /var/www/html/storage \
    && chown www-data:www-data /var/www/html/storage

# Copy our container overrides
COPY docker/app/errors.nginx.conf /container/templates/nginx/snippets/errors.nginx.conf

# Kill requests that never finish (stuck SSE streams, hung docling/LLM calls).
# Without this, one leaked worker per stuck request exhausts pm.max_children and
# new requests (including login) queue forever. Wall-clock based, unlike PHP's
# max_execution_time; keep it above the nginx 1200s stream timeout.
RUN sed -i '/^pm\.max_requests = /a request_terminate_timeout = 1800s' \
        /container/templates/php/fpm/www.conf \
    && grep -q '^request_terminate_timeout = 1800s' /container/templates/php/fpm/www.conf

# Allow the build process to inject a custom cache buster.
# Keep this last so a new cache-buster value does not invalidate expensive build layers.
ARG CACHE_BUSTER=default
ENV APP_CACHE_BUSTER=${CACHE_BUSTER}
