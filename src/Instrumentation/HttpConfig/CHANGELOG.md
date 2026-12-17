# Changelog

Notable changes to `open-telemetry/opentelemetry-config-http`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 0.6.0 - 2026-12-09

### Breaking changes

- Requires `tbachert/spi` 1.0.5. Before, the configuration components were not registered when it was not
  installed ([#781]).

## 0.5.0 - 2026-11-28

### Breaking changes

- Requires PHP 8.2 ([#775]).

## 0.4.1 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-config-http/releases).

[#775]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/775
[#781]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/781
