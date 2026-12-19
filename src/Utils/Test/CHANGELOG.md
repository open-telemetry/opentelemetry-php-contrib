# Changelog

Notable changes to `open-telemetry/test-utils`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 0.4.0 - 2026-12-19

### Added

- `OpenTelemetry\TestUtils\PHPUnit\Extension`, a PHPUnit extension for PHPUnit 10 and later. It loads the
  SDK with in-memory exporters, as `bootstrap-phpunit.php` does, and empties the in-memory storage after
  each test. Its parameters replace the environment the SDK is loaded with ([#794]).
- `OpenTelemetry\TestUtils\InMemorySdk`, which loads the SDK with in-memory exporters and empties the
  in-memory storage from your own bootstrap code ([#794]).

### Changed

- `bootstrap-phpunit.php` sets its six environment variables, such as `OTEL_TRACES_EXPORTER` and
  `OTEL_PHP_TRACES_PROCESSOR`, in `$_SERVER` as well as with `putenv()`. A value for one of them from the
  shell or from a `<server>` element of `phpunit.xml` used to win, and is now replaced. To load the SDK with
  a different value, use the extension's parameters or `InMemorySdk::boot()` ([#794]).

## 0.3.0 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-utils-test/releases).

[#794]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/794
