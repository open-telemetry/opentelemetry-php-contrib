[![Releases](https://img.shields.io/badge/releases-purple)](https://github.com/opentelemetry-php/contrib-auto-pdo/releases)
[![Issues](https://img.shields.io/badge/issues-pink)](https://github.com/open-telemetry/opentelemetry-php/issues)
[![Source](https://img.shields.io/badge/source-contrib-green)](https://github.com/open-telemetry/opentelemetry-php-contrib/tree/main/src/Instrumentation/PDO)
[![Mirror](https://img.shields.io/badge/mirror-opentelemetry--php--contrib-blue)](https://github.com/opentelemetry-php/contrib-auto-pdo)
[![Latest Version](http://poser.pugx.org/open-telemetry/opentelemetry-auto-pdo/v/unstable)](https://packagist.org/packages/open-telemetry/opentelemetry-auto-pdo/)
[![Stable](http://poser.pugx.org/open-telemetry/opentelemetry-auto-pdo/v/stable)](https://packagist.org/packages/open-telemetry/opentelemetry-auto-pdo/)
<!-- package-badges:start -->
[![CI](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-pdo.yml/badge.svg?branch=main)](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-pdo.yml?query=branch%3Amain)
[![Coverage](https://codecov.io/gh/open-telemetry/opentelemetry-php-contrib/branch/main/graph/badge.svg?flag=Instrumentation%2FPDO)](https://app.codecov.io/gh/open-telemetry/opentelemetry-php-contrib?flags%5B0%5D=Instrumentation%2FPDO)
<!-- package-badges:end -->

This is a read-only subtree split of https://github.com/open-telemetry/opentelemetry-php-contrib.

# OpenTelemetry PDO (PHP DataObjects) auto-instrumentation

Please read https://opentelemetry.io/docs/instrumentation/php/automatic/ for instructions on how to
install and configure the extension and SDK.

## Overview

Spans are created for selected `PDO` and `PDOStatement` methods. They follow version 1.45 of the
[semantic conventions for database client spans](https://opentelemetry.io/docs/specs/semconv/db/database-spans/)
and of those for [SQL databases](https://opentelemetry.io/docs/specs/semconv/db/sql/).

The instrumentation is registered through SPI and loaded by the SDK autoloader, so it needs
`OTEL_PHP_AUTOLOAD_ENABLED=true` and the `opentelemetry` extension. Allow the `tbachert/spi` plugin in
your `composer.json`:

```json
{
  "config": {
    "allow-plugins": {
      "tbachert/spi": true
    }
  }
}
```

## Spans

| Method | Span name | Notes |
|---|---|---|
| `PDO::query`, `PDO::exec` | the query summary, such as `SELECT users` | `db.query.text` with its literals replaced |
| `PDOStatement::execute` | the query summary | `db.query.text` as it was prepared, and a link to the `PDO::prepare` span |
| `PDO::beginTransaction`, `PDO::commit`, `PDO::rollBack` | `BEGIN`, `COMMIT` or `ROLLBACK`, followed by the database | `db.operation.name` |
| `PDO::prepare` | `PDO::prepare` | `db.query.text` as it was given |
| `PDOStatement::fetchAll` | `PDOStatement::fetchAll` | a link to the span that made the statement |
| `PDO::__construct`, `PDO::connect` | `PDO::__construct`, `PDO::connect` | |

The last three do not run a query, so they are named after the method.

Every span has the kind `CLIENT` and these attributes, when they are known:

| Attribute | Value |
|---|---|
| `db.system.name` | from the PDO driver: `mysql`, `mariadb`, `postgresql`, `sqlite`, `microsoft.sql_server`, `oracle.db`, `ibm.db2`, `ibm.informix`, `firebirdsql`, or `other_sql` |
| `db.namespace` | the database in the DSN. For SQL Server, the instance and the database, as `instance\|database`. For SQLite, the path of the file, or `memory` |
| `server.address` | the host or the UNIX socket in the DSN |
| `server.port` | the port in the DSN, unless it is the default port of the database |
| `db.query.summary` | the operations of the query and the tables they are on, in the order they appear: `INSERT shipping_details SELECT orders` |
| `db.query.text` | the query, as described under [Query text](#query-text) |
| `db.operation.name` | `BEGIN`, `COMMIT` or `ROLLBACK`, on the spans of a transaction |
| `db.response.status_code`, `error.type` | on a span that failed, as described under [Errors](#errors) |
| `code.function.name`, `code.file.path`, `code.line.number` | the method that was called, and where it was called from |

`db.namespace` is the database the connection was made to. It does not change when a query, such as
`USE`, changes the database of the connection. `mariadb` is told apart from `mysql` by the version the
server sends when the connection is made.

## Query text

The conventions ask that query text is only collected with its literals replaced, unless the query is
parameterized.

- **`PDO::query` and `PDO::exec` send a query as it is.** Every string, number, boolean, and binary or
  hexadecimal literal in it is replaced by `?`, and a list such as `IN (1, 2, 3)` is reported as
  `IN (?)`. `SELECT * FROM users WHERE name = 'alice' LIMIT 10` is reported as
  `SELECT * FROM users WHERE name = ? LIMIT ?`.
- **A prepared statement is parameterized.** Its text is reported as it was prepared, including any
  literal that was written into it. Pass values as parameters to keep them out of your telemetry.
- **Parameter values are never recorded.**
- **Query text is limited to 8192 bytes**, and a summary to 255 characters.

The query is read according to the database: MySQL and MariaDB take a string in double quotes and a
backslash as an escape, and PostgreSQL takes a string between dollar signs.

## Errors

A span is marked as failed when the call throws, and when it returns `false` with
`PDO::ERRMODE_SILENT` or `PDO::ERRMODE_WARNING`.

- `db.response.status_code` is the error code of the database for MySQL, MariaDB, SQL Server, Oracle,
  SQLite and Db2, such as `1146`, and SQLSTATE for PostgreSQL, such as `42P01`. For another database
  it is both, as `42000/1071`.
- `error.type` is the class of the exception that was thrown, such as `PDOException`. For a call that
  failed without throwing, it is the value of `db.response.status_code`.

## Configuration

The instrumentation can be disabled via [runtime configuration](https://opentelemetry.io/docs/instrumentation/php/sdk/#configuration):

```shell
OTEL_PHP_DISABLED_INSTRUMENTATIONS=pdo
```

`PDOStatement::fetchAll` spans link to the span that made the statement. If the UI you view telemetry
in does not show links between spans, you can add the text of the statement's query to them:

```shell
OTEL_PHP_INSTRUMENTATION_PDO_DISTRIBUTE_STATEMENT_TO_LINKED_SPANS=true
```

or in `php.ini`:

```
otel.instrumentation.pdo.distribute_statement_to_linked_spans = true
```

With [declarative configuration](https://opentelemetry.io/docs/languages/sdk-configuration/declarative-configuration/):

```yaml
instrumentation/development:
  php:
    pdo:
      enabled: true
      distribute_statement_to_linked_spans: false
```

## Database Context Propagation

Enable context propagation for database queries (pdo_mysql, pdo_pgsql only) by installing the following packages:
```shell
composer require open-telemetry/opentelemetry-sqlcommenter
```
Currently, only the following functions support context propagation:
* `PDO::query`
* `PDO::exec`

The comment is added to the query that is sent. It is only part of `db.query.text` when
`OTEL_PHP_SQLCOMMENTER_ATTRIBUTE=true`.
