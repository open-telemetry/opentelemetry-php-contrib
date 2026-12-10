# Changelog

Notable changes to `open-telemetry/opentelemetry-auto-wordpress`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 0.3.1 - 2026-12-10

### Fixed

- The root span now sets `http.request.method`, `server.address` and `server.port`. The `wp_initial_constants` hook referenced two attribute classes it never imported, so it failed before starting the span. [#785](https://github.com/open-telemetry/opentelemetry-php-contrib/pull/785)

## 0.3.0 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-auto-wordpress/releases).
