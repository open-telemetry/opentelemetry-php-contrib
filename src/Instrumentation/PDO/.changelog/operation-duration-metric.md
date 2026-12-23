### Breaking changes

- Requires `open-telemetry/api` 1.1 or later.
- Metrics are on by default. With the default `OTEL_METRICS_EXPORTER=otlp`, a setup that exports traces only now
  also sends metrics, to the default OTLP endpoint unless one is set. Set `OTEL_METRICS_EXPORTER=none`, or disable
  the `io.opentelemetry.contrib.php.pdo` meter, to turn them off.
- `db.system.name` uses the semantic conventions 1.36 values `microsoft.sql_server`, `oracle.db` and `ibm.db2`,
  not `mssql`, `oracle` and `db2`. Update queries and dashboards that match the old values.

### Added

- The `db.client.operation.duration` histogram, for `PDO::query`, `PDO::exec` and `PDOStatement::execute`. The
  README lists its attributes.

### Fixed

- Spans get an error status when an operation returns `false` in `PDO::ERRMODE_SILENT` or `PDO::ERRMODE_WARNING`.
  They only got one when it threw.
