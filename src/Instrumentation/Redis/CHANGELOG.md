# Changelog

Notable changes to `open-telemetry/opentelemetry-auto-redis`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

### Added

- Auto-instrumentation for the phpredis extension (`ext-redis`), for Predis and for the Relay extension
  (`ext-relay`). All report the same spans, which follow the Redis semantic conventions ([#786]).

[#786]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/786
