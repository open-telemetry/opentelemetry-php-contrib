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
Auto-instrumentation hooks are registered via composer, and spans will automatically be created for
selected `PDO` and `PDOStatement` methods.

## Configuration

The extension can be disabled via [runtime configuration](https://opentelemetry.io/docs/instrumentation/php/sdk/#configuration):

```shell
OTEL_PHP_DISABLED_INSTRUMENTATIONS=pdo
```
                     
In case UI used to view telemetry data does not support links between spans (for example newrelic),
you can optionally enable setting db statements attribute to `fetchAll` and `execute` spans using 
configuration directive:
```
otel.instrumentation.pdo.distribute_statement_to_linked_spans = true
```
or environment variable:
```shell
OTEL_PHP_INSTRUMENTATION_PDO_DISTRIBUTE_STATEMENT_TO_LINKED_SPANS=true
```

## Metrics

The instrumentation records the stable
[`db.client.operation.duration`](https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/database/database-metrics.md#metric-dbclientoperationduration)
histogram, in seconds, for `PDO::query`, `PDO::exec` and `PDOStatement::execute`. `execute` is recorded for
statements from `PDO::prepare` only. Each value is the duration of the operation's span.

| Attribute | When |
|-----------|------|
| `db.system.name` | Always |
| `db.namespace` | When the DSN names the database |
| `server.address`, `server.port` | When the DSN has them |
| `db.response.status_code` | When the operation fails and PDO has error information |
| `error.type` | When the operation fails |

An operation fails when it throws, or when it returns `false` in `PDO::ERRMODE_SILENT` or `PDO::ERRMODE_WARNING`.
`db.response.status_code` comes from the error information, `PDOException::$errorInfo` or `errorInfo()`:

- the SQLSTATE for PostgreSQL
- `ORA-` and the error number for Oracle, such as `ORA-00942`
- the driver's error code for other databases, or the SQLSTATE when there is none

`error.type` is the same value. Without error information, it is the exception's class name, or `_OTHER`.

### Turn metrics off

Metrics are exported whenever the SDK has a metrics exporter, and `OTEL_METRICS_EXPORTER` defaults to `otlp`. If you
export traces only, turn metrics off, or the SDK sends them to the default OTLP endpoint at the end of each request:

```shell
OTEL_METRICS_EXPORTER=none
```

To turn off this instrumentation's metrics only, disable its meter in
[declarative configuration](https://opentelemetry.io/docs/languages/php/sdk/#configuration):

```yaml
meter_provider:
  meter_configurator/development:
    meters:
      - name: io.opentelemetry.contrib.php.pdo
        config:
          enabled: false
```

### Short-lived processes

Under PHP-FPM, each request exports its own metrics, and cumulative series from many processes don't add up. Use
delta temporality:

```shell
OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta
```

## Database Context Propagation

Enable context propagation for database queries (pdo_mysql, pdo_pgsql only) by installing the following packages:
```shell
composer require open-telemetry/opentelemetry-sqlcommenter
```
Currently, only the following functions support context propagation:
* `PDO::query`
* `PDO::exec`
