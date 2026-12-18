# Build args declared before the first FROM are usable in FROM instructions.
ARG PHP_IMAGE=php:8.6@sha256:060926276f19a3b1044404d9494dc55203f73609e9a76e871f0866cb10d399ed
ARG OPENTELEMETRY_VERSION=1.5.0
ARG PIE_VERSION=1.6.0
ARG PIE_SHA256=81041b276f4e23dfdfa6dc941e5745f9adec824a1bcf6141e226181ef43f519e

# Parameterized extension builder — driven by docker-bake.hcl.
FROM ${PHP_IMAGE} AS builder
ARG OPENTELEMETRY_VERSION
ARG PIE_VERSION
ARG PIE_SHA256
ARG LIBC=glibc
ARG THREAD=non-zts

WORKDIR /build/${LIBC}/${THREAD}

RUN if [ "${LIBC}" = "musl" ]; then \
      apk add autoconf build-base libtool pkgconfig unzip; \
    else \
      apt-get update && apt-get install -y zlib1g-dev libzip-dev unzip && docker-php-ext-install zip; \
    fi \
    && curl -fsSL https://github.com/php/pie/releases/download/${PIE_VERSION}/pie.phar -o /usr/local/bin/pie \
    && echo "${PIE_SHA256}  /usr/local/bin/pie" | sha256sum -c - \
    && chmod +x /usr/local/bin/pie \
    && pie install open-telemetry/ext-opentelemetry:${OPENTELEMETRY_VERSION} \
    && cp /usr/local/lib/php/extensions/no-debug-${THREAD}-*/opentelemetry.so .

COPY --from=composer:2@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 /usr/bin/composer /usr/bin/composer
COPY composer.json .
RUN composer install --ignore-platform-reqs
RUN mv vendor/* . && rm -rf vendor composer.json composer.lock

FROM scratch AS artifact
COPY --from=builder /build /build
