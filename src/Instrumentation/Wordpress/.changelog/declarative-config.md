### Breaking changes

- Requires PHP 8.2 and `open-telemetry/api` 1.10 or later.
- The instrumentation is registered by the SDK autoloader, so it needs `OTEL_PHP_AUTOLOAD_ENABLED=true`. Before, loading Composer's autoloader was enough.
- `WordpressInstrumentation::register()` implements the `Instrumentation` interface, and is no longer static.

### Added

- Declarative configuration can turn the instrumentation off, with `enabled: false` under `instrumentation/development.php.wordpress`.
