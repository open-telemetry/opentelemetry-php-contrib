[![Releases](https://img.shields.io/badge/releases-purple)](https://github.com/opentelemetry-php/contrib-auto-wordpress/releases)
[![Issues](https://img.shields.io/badge/issues-pink)](https://github.com/open-telemetry/opentelemetry-php/issues)
[![Source](https://img.shields.io/badge/source-contrib-green)](https://github.com/open-telemetry/opentelemetry-php-contrib/tree/main/src/Instrumentation/Wordpress)
[![Mirror](https://img.shields.io/badge/mirror-opentelemetry--php--contrib-blue)](https://github.com/opentelemetry-php/contrib-auto-wordpress)
[![Latest Version](http://poser.pugx.org/open-telemetry/opentelemetry-auto-wordpress/v/unstable)](https://packagist.org/packages/open-telemetry/opentelemetry-auto-wordpress/)
[![Stable](http://poser.pugx.org/open-telemetry/opentelemetry-auto-wordpress/v/stable)](https://packagist.org/packages/open-telemetry/opentelemetry-auto-wordpress/)
<!-- package-badges:start -->
[![CI](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-wordpress.yml/badge.svg?branch=main)](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-wordpress.yml?query=branch%3Amain)
[![Coverage](https://codecov.io/gh/open-telemetry/opentelemetry-php-contrib/branch/main/graph/badge.svg?flag=Instrumentation%2FWordpress)](https://app.codecov.io/gh/open-telemetry/opentelemetry-php-contrib?flags%5B0%5D=Instrumentation%2FWordpress)
<!-- package-badges:end -->

This is a read-only subtree split of https://github.com/open-telemetry/opentelemetry-php-contrib.

# OpenTelemetry Wordpress auto-instrumentation

Please read https://opentelemetry.io/docs/instrumentation/php/automatic/ for instructions on how to
install and configure the extension and SDK.

## Requirements

* PHP 8.2 or later
* OpenTelemetry extension
* OpenTelemetry SDK 1.20 or later, and an exporter (required to actually export traces)
* WordPress installation
* OpenTelemetry [SDK Autoloading](https://github.com/open-telemetry/opentelemetry-php/blob/main/examples/autoload_sdk.php) configured

## Overview
OpenTelemetry depends on composer, unlike Wordpress. This extension was developed against
[johnpbloch/wordpress-core](https://github.com/johnpbloch/wordpress-core-installer),
but it should also work with other installation methods.

An example in Docker of extending the official Wordpress image to enable
auto-instrumentation: https://github.com/open-telemetry/opentelemetry-php-contrib/tree/main/examples/instrumentation/Wordpress

### apache

Configure (eg via `.htaccess`) a PHP prepend file to initialize composer:

```
php_value auto_prepend_file /var/www/vendor/autoload.php
```

This will install the composer autoloader before running Wordpress. As part of composer autoloading,
the OpenTelemetry SDK autoloader runs, and registers this instrumentation. That needs
`OTEL_PHP_AUTOLOAD_ENABLED=true`.

## Installation via composer

```bash
$ composer require open-telemetry/opentelemetry-auto-wordpress
```

## Configuration

The instrumentation reads its options from environment variables, or from the
`instrumentation/development.php.wordpress` node of a declarative configuration file when
`OTEL_CONFIG_FILE` is set.

### Disable the instrumentation

With environment variables:

```shell
OTEL_PHP_DISABLED_INSTRUMENTATIONS=wordpress
```

With a configuration file:

```yaml
instrumentation/development:
  php:
    wordpress:
      enabled: false
```

### Record the query text of database spans

`wpdb.query` spans leave out `db.query.text` by default. `wpdb::prepare()` puts the values into the
query text, so it can hold personal data, and the semantic conventions don't allow unsanitized query
text by default. To record it anyway, set `capture_db_query_text` in a configuration file:

```yaml
instrumentation/development:
  php:
    wordpress:
      capture_db_query_text: true
```

There is no environment variable for this option.

### Configure the HTTP server span

The server span follows the HTTP options of
[open-telemetry/opentelemetry-config-http](https://github.com/opentelemetry-php/contrib-config-http).
For example, the values of sensitive query parameters in `url.query` are replaced by `REDACTED`, and
`http.request.body.size` is recorded only with `capture_request_body_size`:

```yaml
instrumentation/development:
  general:
    sanitization:
      url:
        sensitive_query_parameters: [ token, sig ]
  php:
    http:
      server:
        capture_request_body_size: true
```