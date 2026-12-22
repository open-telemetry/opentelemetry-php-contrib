# Changelog

Notable changes to `open-telemetry/opentelemetry-propagation-cloudtrace`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 0.2.2 - 2026-12-10

### Fixed

- No longer triggers a PHP 8.6 warning when converting a hex trace ID larger than `PHP_INT_MAX` to decimal. [#785](https://github.com/open-telemetry/opentelemetry-php-contrib/pull/785)
- Converting a hex number with a `0x` prefix to decimal no longer returns a wrong result when the value is `PHP_INT_MAX` or more. [#785](https://github.com/open-telemetry/opentelemetry-php-contrib/pull/785)

## 0.2.1 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-propagator-cloudtrace/releases).
