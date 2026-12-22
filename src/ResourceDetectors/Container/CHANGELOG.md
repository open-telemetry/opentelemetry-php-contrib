# Changelog

Notable changes to `open-telemetry/detector-container`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 1.4.1 - 2026-12-19

### Fixed

- The container id read from a cgroup v1 file no longer starts with a colon when containerd uses the systemd cgroup driver ([#807]).

## 1.4.0 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-detector-container/releases).

[#807]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/807
