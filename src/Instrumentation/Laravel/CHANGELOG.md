# Changelog

Notable changes to `open-telemetry/opentelemetry-auto-laravel`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

### Breaking changes

- Every instrumentation scope reports schema URL 1.45.0. Most reported 1.24.0, and the HTTP client, query and
  Redis scopes reported none.
- `http.request.method` is `_OTHER` for a method the HTTP conventions do not list, on server and client spans. The
  method as sent is in `http.request.method_original`, and the span name starts with `HTTP` instead of the method.
- `network.protocol.version` on HTTP server spans is the version alone, such as `1.1`, before the response is
  known. It was `HTTP/1.1`.
- `db.namespace` on Redis spans is a string, as the conventions define it. It was an integer.
- `server.port` on query spans is an integer when the connection configures the port as a string.

### Added

- `error.type` on spans that end with an exception, on HTTP server spans for a 5xx response, and on HTTP client
  spans for a 4xx or 5xx response or a failed connection.
- `messaging.operation.name` and `messaging.operation.type` on queue spans.
- `messaging.destination.name` on spans for the `database` queue.
- `messaging.system.name` and `messaging.destination.name` on the span for `Queue::later()`.
- `network.peer.port` on HTTP server spans.
- `server.port` on Redis spans.

### Fixed

- The span for `Queue::bulk()` reports the queue it was given in `messaging.destination.name`, not the default
  queue.

## 1.11.0 - 2026-11-28

### Breaking changes

- Requires `open-telemetry/sem-conv` 1.45 ([#772]).
- Queue spans set `messaging.system.name` instead of `messaging.system`, and SQS jobs report `aws.sqs` instead of
  `aws_sqs`, following semantic conventions 1.45. Update queries and dashboards that use the old attribute ([#772]).
- The queue hooks' instrumentation scope reports schema URL 1.45.0 instead of 1.24.0 ([#772]).
- Requires PHP 8.2 ([#775]).

### Fixed

- Queue hooks no longer fail with `Undefined constant MessagingIncubatingAttributes::MESSAGING_SYSTEM` when
  `open-telemetry/sem-conv` 1.45 is installed, so queue spans are recorded again ([#772]).

## 1.10.0 and earlier

See the [GitHub releases](https://github.com/opentelemetry-php/contrib-auto-laravel/releases).

[#772]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/772
[#775]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/775
