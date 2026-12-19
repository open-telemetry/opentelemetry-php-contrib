### Breaking changes

- Requires `open-telemetry/api` 1.1 or later.

### Added

- The `db.client.operation.duration` histogram, for `PDO::query`, `PDO::exec` and `PDOStatement::execute`. The
  README lists its attributes.

### Changed

- Metrics are on by default. With the default `OTEL_METRICS_EXPORTER=otlp`, a setup that exports traces only now
  also sends metrics, to the default OTLP endpoint unless one is set. Set `OTEL_METRICS_EXPORTER=none`, or disable
  the `io.opentelemetry.contrib.php.pdo` meter, to turn them off.
