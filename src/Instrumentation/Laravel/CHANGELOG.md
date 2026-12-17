# Changelog

Notable changes to `open-telemetry/opentelemetry-auto-laravel`. Loosely follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), with a Breaking changes section first so
upgraders can check them in one place.

## Unreleased

## 1.12.0 - 2026-12-10

### Breaking changes

- Requires `tbachert/spi` 1.0.5. Before, the instrumentation registered nothing when it was not installed
  ([#780]).

### Fixed

- The HTTP kernel hook no longer disables the request validation of `symfony/http-foundation`. Requests with a
  malformed or untrusted `Host` header, an invalid method override or conflicting forwarded headers are rejected
  again, instead of being served: with a 400, or a 404 on Laravel 10. Their spans omit `server.address` and
  `url.full`, which were empty strings before. The spans of requests with no host omit them too. The span of a
  request with an invalid method override is named `HTTP`, with `http.request.method` set to `_OTHER` and the
  method of the request line in `http.request.method_original`. The name and the method were `unknown`.
- Query and Redis spans no longer throw a `TypeError` when Laravel reports an event without a duration. The span
  then starts when the event is received ([#779]).
- Query and Redis spans no longer start after they end. The start was calculated with floats, which cannot hold a
  nanosecond timestamp exactly, so it could land up to 256 nanoseconds late ([#779]).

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
[#779]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/779
[#780]: https://github.com/open-telemetry/opentelemetry-php-contrib/pull/780
