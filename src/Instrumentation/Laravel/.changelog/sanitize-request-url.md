### Added

- The HTTP server span's `url.full` and `url.query` are sanitized with the URI sanitizers of
  `open-telemetry/opentelemetry-config-http`. By default, that redacts the user info and the values of the query
  parameters the URL semantic conventions list as sensitive. If the URL cannot be sanitized, the two attributes are
  left off the span.

### Changed

- Requires `open-telemetry/opentelemetry-config-http`, and a PSR-17 implementation
  (`psr/http-factory-implementation`), which `php-http/discovery` finds.
- The response propagator comes from the instrumentation context instead of the globals.
