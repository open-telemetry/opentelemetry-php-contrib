# Changelog

Notable changes to `open-telemetry/opentelemetry-config-http`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

### Breaking changes

- Requires `open-telemetry/api` 1.14, for the general sanitization options ([#783]).

### Added

- The `default` sanitizer follows `instrumentation/development.general.sanitization.url.sensitive_query_parameters`
  of declarative configuration. The list replaces the default list of redacted query parameters, and an empty list
  disables their redaction ([#783]).
- `HttpConfig::fromConfigProperties()` returns the `HttpConfig` an instrumentation should use, with the general
  sanitization options applied. Use it in place of `$configuration->get(HttpConfig::class) ?? new HttpConfig()`
  ([#783]).
- `Sanitization` and `UrlSanitization`, typed views of the general sanitization options, and
  `HttpConfig::withSanitization()` to apply them ([#783]).
- `UrlSanitizationAware`, for sanitizers that follow the general URL sanitization options ([#783]).

## 0.5.0 - 2026-11-28

### Breaking changes

- Requires PHP 8.2 ([#775]).

## 0.4.1 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-config-http/releases).

[#775]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/775
[#783]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/783
