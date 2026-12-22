### Breaking changes

- The instrumentation is registered through SPI, and the SDK autoloader loads it. It needs
  `OTEL_PHP_AUTOLOAD_ENABLED=true` and the `tbachert/spi` plugin allowed in `composer.json`, and is no
  longer registered when you set up the SDK yourself.
- `PDOInstrumentation::register()` is no longer static, and `PDOInstrumentation` is final.
- Requires `open-telemetry/api` 1.10, `open-telemetry/sem-conv` 1.45 and `tbachert/spi` 1.0.5.
- Spans follow semantic conventions 1.45, and the instrumentation scope reports schema URL 1.45.0
  instead of 1.36.0. Update queries and dashboards that use the old names and values:
  - `PDO::query`, `PDO::exec` and `PDOStatement::execute` spans are named after the summary of their
    query, such as `SELECT users`, and no longer after the method.
  - `PDO::beginTransaction`, `PDO::commit` and `PDO::rollBack` spans are named `BEGIN`, `COMMIT` and
    `ROLLBACK`, followed by the database.
  - `db.system.name` is `microsoft.sql_server`, `oracle.db` and `ibm.db2` in place of `mssql`, `oracle`
    and `db2`, and `mariadb` for a MariaDB server.
  - `server.port` is left out when it is the default port of the database.
- `db.query.text` on `PDO::query` and `PDO::exec` spans has every literal replaced by `?`. The text of
  a prepared statement is reported as it was prepared.
- `db.query.text` is limited to 8192 bytes.

### Added

- `db.query.summary` on `PDO::query`, `PDO::exec` and `PDOStatement::execute` spans.
- `db.query.text` on `PDOStatement::execute` spans, whatever
  `OTEL_PHP_INSTRUMENTATION_PDO_DISTRIBUTE_STATEMENT_TO_LINKED_SPANS` is set to. The setting now only
  adds it to `PDOStatement::fetchAll` spans.
- `db.operation.name` on the spans of a transaction.
- `db.response.status_code` and `error.type` on spans that failed. A call that returns `false`
  without throwing, with `PDO::ERRMODE_SILENT` or `PDO::ERRMODE_WARNING`, is now marked as failed.
- `db.namespace` includes the instance for a named instance of SQL Server, and `server.address` is
  the UNIX socket for a connection made through one.
- `PDOStatement::fetchAll` spans for a statement that `PDO::query` returned have the attributes of the
  connection, and link to the `PDO::query` span.
- Declarative configuration, under `instrumentation/development` as `php.pdo`. Set `enabled: false`
  to turn it off.

### Changed

- `ext-opentelemetry` is suggested, not required. Without it the instrumentation is skipped. It used
  to raise a warning.

### Fixed

- A DSN whose parameters are separated by spaces, as the `pgsql` driver allows, no longer puts the
  parameters after the host, which can include the password, into `server.address`.
