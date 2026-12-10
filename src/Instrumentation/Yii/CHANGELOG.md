# Changelog

Notable changes to `open-telemetry/opentelemetry-auto-yii`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 0.4.2 - 2026-12-10

### Fixed

- The controller hook no longer fails on Yii older than 2.0.36, which has no `Controller::$request`, or when the controller has no web request. The span name is left unchanged and `http.route` is still set. [#785](https://github.com/open-telemetry/opentelemetry-php-contrib/pull/785)

## 0.4.1 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-auto-yii/releases).
