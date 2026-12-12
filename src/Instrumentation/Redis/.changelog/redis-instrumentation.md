### Added

- Auto-instrumentation for the phpredis extension (`ext-redis`), for Predis and for the Relay extension
  (`ext-relay`). All report the same spans, which follow the Redis semantic conventions.
- One client can be disabled while the others stay instrumented: name `phpredis`, `predis` or `relay` in
  `OTEL_PHP_DISABLED_INSTRUMENTATIONS`, or in `disabled_clients` with declarative configuration.
