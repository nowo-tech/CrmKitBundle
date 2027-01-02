# PHP 8.2 Alpine for development and tests
FROM php:8.2-cli-alpine

RUN apk add --no-cache \
    git \
    unzip \
    bash \
    libzip-dev \
    postgresql-dev \
    icu-dev \
    icu-data-full \
    nodejs \
    npm

# 0.4.0: pnpm for the import modal's TypeScript (make assets / make test-ts, REQ-ASSETS-001)
RUN npm install -g pnpm@10

# intl: optional for the bundle (amounts by locale) and icu-data-full for every language; the tests run both ways.
# pdo_mysql / pdo_pgsql: Database suite on MySQL, MariaDB and PostgreSQL (make test-with-db, REQ-TEST-005)
RUN docker-php-ext-install -j2 zip intl pdo_mysql pdo_pgsql

# PCOV for code coverage
RUN apk add --no-cache $PHPIZE_DEPS \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN git config --global --add safe.directory /app

WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PATH="/app/vendor/bin:${PATH}"
