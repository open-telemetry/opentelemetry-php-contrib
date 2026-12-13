### Added

- `OpenTelemetry\TestUtils\PHPUnit\Extension`, a PHPUnit extension for PHPUnit 10 and later. It loads the
  SDK with in-memory exporters, as `bootstrap-phpunit.php` does, and empties the in-memory storage after
  each test. Its parameters replace the environment the SDK is loaded with.
- `OpenTelemetry\TestUtils\InMemorySdk`, which loads the SDK with in-memory exporters and empties the
  in-memory storage from your own bootstrap code.

### Fixed

- `bootstrap-phpunit.php` sets its environment variables in `$_SERVER` too. `OTEL_TRACES_EXPORTER` and the
  other variables it sets no longer lose to a value from the real environment.
