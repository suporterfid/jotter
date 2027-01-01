# syntax=docker/dockerfile:1

# Same PHP as docker/php/Dockerfile. The composer:2 image ships its own PHP,
# which moves on its own schedule and broke the lock file's platform check (#461).
FROM php:8.5.14-cli AS vendor

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        libicu-dev \
        libonig-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        mbstring \
        zip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
# jotter_extra_ca: optional build secret from compose.ca.yaml (a TLS-intercepting
# proxy's CA bundle). Absent in a normal build; never stored in a layer.
RUN --mount=type=secret,id=jotter_extra_ca,required=false \
    if [ -s /run/secrets/jotter_extra_ca ]; then export SSL_CERT_FILE=/run/secrets/jotter_extra_ca GIT_SSL_CAINFO=/run/secrets/jotter_extra_ca; fi; \
    composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

FROM node:22-bookworm-slim AS frontend

ARG RELEASE_VERSION=0.0.0-dev

WORKDIR /app/frontend

COPY frontend/package.json frontend/package-lock.json ./
RUN --mount=type=secret,id=jotter_extra_ca,required=false \
    if [ -s /run/secrets/jotter_extra_ca ]; then export NODE_EXTRA_CA_CERTS=/run/secrets/jotter_extra_ca; fi; \
    npm ci

COPY frontend/ ./
ENV VITE_APP_VERSION="${RELEASE_VERSION}"
RUN npm run build

FROM alpine:3.21 AS release

# Git tag when HEAD is tagged, otherwise 0.0.0-<short sha>. Written to VERSION
# inside the artifact and exposed by GET /api/auth/config and GET /api/health.
ARG RELEASE_VERSION=0.0.0-dev

RUN --mount=type=secret,id=jotter_extra_ca,required=false \
    if [ -s /run/secrets/jotter_extra_ca ]; then export SSL_CERT_FILE=/run/secrets/jotter_extra_ca; fi; \
    apk add --no-cache zip

WORKDIR /release

COPY --from=vendor /app /release/app
COPY --from=frontend /app/public/build /release/app/public/build
COPY --from=frontend /app/public/manifest.webmanifest /release/app/public/manifest.webmanifest
COPY --from=frontend /app/public/manifest-ttai.webmanifest /release/app/public/manifest-ttai.webmanifest
COPY --from=frontend /app/public/offline.html /release/app/public/offline.html
COPY --from=frontend /app/public/service-worker.js /release/app/public/service-worker.js

RUN printf '%s\n' "${RELEASE_VERSION}" > /release/app/VERSION

RUN cd /release/app \
    && rm -rf \
        .git \
        .github \
        docker \
        docs \
        frontend \
        node_modules \
        scripts \
        tests \
        database/factories \
        resources/css \
        resources/js \
        compose.yaml \
        compose.ci.yaml \
        Makefile \
        phpunit.xml \
        .dockerignore \
        .editorconfig \
        .gitattributes \
        .gitignore \
        .claude \
        AGENTS.md \
        CLAUDE.md \
        HANDOFF.md \
        STATUS.md \
        BACKLOG.md \
    && rm -f .env .env.backup .env.production auth.json \
    # Defense in depth on top of .dockerignore: a stale bootstrap/cache/*.php
    # from the build context (e.g. a local `artisan optimize` run with dev
    # dependencies installed) would hardcode dev-only service providers
    # (e.g. laravel/pail) into the release, fataling on the --no-dev vendor
    # at runtime. Guarantee an empty cache regardless of build-context state.
    && rm -f bootstrap/cache/*.php \
    && mkdir -p storage/app/private storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && find storage bootstrap/cache -type d -exec chmod 775 {} \;

RUN cd /release \
    && zip -q -r "/jotter-release-${RELEASE_VERSION}.zip" app \
    && cd / \
    && sha256sum "jotter-release-${RELEASE_VERSION}.zip" > "jotter-release-${RELEASE_VERSION}.zip.sha256"

FROM scratch AS export

COPY --from=release /release/app /app
COPY --from=release /jotter-release-*.zip /
COPY --from=release /jotter-release-*.zip.sha256 /
