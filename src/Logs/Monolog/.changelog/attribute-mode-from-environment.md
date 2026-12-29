### Added

- The attribute mode can be set in a declarative configuration file, as `attribute_mode` under
  `instrumentation/development`, `php`, `monolog`.

### Fixed

- `OTEL_PHP_MONOLOG_ATTRIB_MODE` is read again. Since 1.3.1, a handler that was not given a
  `HandlerConfiguration` always used the `psr3` mode. A handler now takes the configuration that
  the SDK autoloader loaded, so the variable applies when `OTEL_PHP_AUTOLOAD_ENABLED=true`.
  Without the SDK autoloader, pass a `HandlerConfiguration` to the handler.

### Changed

- The package registers its components in `_register.php`, as the other packages do, and requires
  `tbachert/spi`.

### Deprecated

- `Handler::OTEL_PHP_MONOLOG_ATTRIB_MODE`. Use `HandlerEnvLoader::OTEL_PHP_MONOLOG_ATTRIB_MODE`, as
  the handler does not read the environment.
