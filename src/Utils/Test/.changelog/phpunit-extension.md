### Added

- `OpenTelemetry\TestUtils\PHPUnit\Extension`, a PHPUnit extension for PHPUnit 10 and later. It loads the
  SDK with in-memory exporters, as `bootstrap-phpunit.php` does, and empties the in-memory storage after
  each test. Its parameters replace the environment the SDK is loaded with.
- `OpenTelemetry\TestUtils\InMemorySdk`, which loads the SDK with in-memory exporters and empties the
  in-memory storage from your own bootstrap code.

### Changed

- `bootstrap-phpunit.php` sets its six environment variables, such as `OTEL_TRACES_EXPORTER` and
  `OTEL_PHP_TRACES_PROCESSOR`, in `$_SERVER` as well as with `putenv()`. A value for one of them from the
  shell or from a `<server>` element of `phpunit.xml` used to win, and is now replaced. To load the SDK with
  a different value, use the extension's parameters or `InMemorySdk::boot()`.
