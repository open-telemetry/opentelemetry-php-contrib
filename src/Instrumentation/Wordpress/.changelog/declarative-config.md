### Breaking changes

- Requires PHP 8.2 and `open-telemetry/api` 1.14 or later, and depends on `open-telemetry/opentelemetry-config-http`. Conflicts with `open-telemetry/sdk` older than 1.20.
- The instrumentation is registered by the SDK autoloader, so it needs `OTEL_PHP_AUTOLOAD_ENABLED=true`. Before, loading Composer's autoloader was enough.
- `WordpressInstrumentation::register()` implements the `Instrumentation` interface, and is no longer static.
- The server span is named after the request method, such as `GET`, not `GET /index.php`. The semantic conventions don't allow a path or script name in the span name, and WordPress has no route template to use.
- The server span no longer sets `url.full`, which the semantic conventions define for client spans only. Use `url.scheme`, `url.path` and `url.query`.
- `http.request.body.size` is opt-in, as the semantic conventions require. Set `capture_request_body_size: true` under `instrumentation/development.php.http.server` to keep it.
- `wpdb.query` spans no longer record `db.query.text` by default, because `wpdb::prepare()` puts the values into the query and the semantic conventions don't allow unsanitized text by default. Set `capture_db_query_text: true` under `instrumentation/development.php.wordpress` to keep it.

### Added

- Declarative configuration can turn the instrumentation off, with `enabled: false` under `instrumentation/development.php.wordpress`.

### Changed

- A missing ext-opentelemetry is reported in the SDK's internal log, which `OTEL_LOG_LEVEL` and `OTEL_PHP_LOG_DESTINATION` control, instead of with `trigger_error()`. An application's error handler no longer sees it.

### Fixed

- The server span sets `url.query`, with the values of sensitive parameters such as `sig` replaced by `REDACTED`. A `sensitive_query_parameters` list in declarative configuration replaces the default list.
- `server.port` is set to 80 or 443 from the scheme when the Host header has no port.
- A request method outside the known list is recorded as `_OTHER`, with the method in `http.request.method_original`, and the span name starts with `HTTP`. The list comes from `open-telemetry/opentelemetry-config-http`.
- The server span ends after WordPress's `shutdown` action, so spans from shutdown callbacks belong to the request's trace.
- The `wpdb.query`, `wpdb.db_connect` and `wpdb.close` spans set `db.system.name` to `mysql`.
- `user_agent.original` and `server.address` are left out, not set to an empty string, when the request has no User-Agent or Host header.
