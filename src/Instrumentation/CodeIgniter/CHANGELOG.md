# Changelog

Notable changes to `open-telemetry/opentelemetry-auto-codeigniter`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 0.3.2 - 2026-12-10

### Fixed

- No longer calls `ReflectionProperty::setAccessible()`, which has had no effect since PHP 8.1 and is deprecated since PHP 8.5. [#785](https://github.com/open-telemetry/opentelemetry-php-contrib/pull/785)

## 0.3.1 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-auto-codeigniter/releases).
