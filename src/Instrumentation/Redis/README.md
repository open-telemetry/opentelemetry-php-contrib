[![Releases](https://img.shields.io/badge/releases-purple)](https://github.com/opentelemetry-php/contrib-auto-redis/releases)
[![Issues](https://img.shields.io/badge/issues-pink)](https://github.com/open-telemetry/opentelemetry-php/issues)
[![Source](https://img.shields.io/badge/source-contrib-green)](https://github.com/open-telemetry/opentelemetry-php-contrib/tree/main/src/Instrumentation/Redis)
[![Mirror](https://img.shields.io/badge/mirror-opentelemetry--php--contrib-blue)](https://github.com/opentelemetry-php/contrib-auto-redis)
[![Latest Version](http://poser.pugx.org/open-telemetry/opentelemetry-auto-redis/v/unstable)](https://packagist.org/packages/open-telemetry/opentelemetry-auto-redis/)
[![Stable](http://poser.pugx.org/open-telemetry/opentelemetry-auto-redis/v/stable)](https://packagist.org/packages/open-telemetry/opentelemetry-auto-redis/)
<!-- package-badges:start -->
[![CI](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-redis.yml/badge.svg?branch=main)](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-instrumentation-redis.yml?query=branch%3Amain)
[![Coverage](https://codecov.io/gh/open-telemetry/opentelemetry-php-contrib/branch/main/graph/badge.svg?flag=Instrumentation%2FRedis)](https://app.codecov.io/gh/open-telemetry/opentelemetry-php-contrib?flags%5B0%5D=Instrumentation%2FRedis)
<!-- package-badges:end -->

This is a read-only subtree split of https://github.com/open-telemetry/opentelemetry-php-contrib.

# OpenTelemetry Redis auto-instrumentation

Please read https://opentelemetry.io/docs/instrumentation/php/automatic/ for instructions on how to
install and configure the extension and SDK.

## Overview

Creates a span for each command an application sends to Redis. One package covers these clients:

| Client | What is hooked |
|---|---|
| [phpredis](https://github.com/phpredis/phpredis) (`ext-redis`), the `Redis` class | every command method |
| [Predis](https://github.com/predis/predis) | `Client::executeCommand()`, pipelines and transactions |
| [Relay](https://relay.so) (`ext-relay`), the `Relay\Relay` class | every command method |

Each client is only instrumented when it is installed. `RedisCluster`, `Relay\Cluster` and other clients are not
covered yet.

## Telemetry

Every client reports through the same code, so the spans are the same whichever client sent the command. They
follow the [Redis semantic conventions](https://opentelemetry.io/docs/specs/semconv/database/redis/), version 1.45.

| | |
|---|---|
| Span name | the command, such as `GET` |
| Span kind | `CLIENT` |
| `db.system.name` | `redis` |
| `db.operation.name` | the command |
| `db.query.text` | the command and its key, with every other argument replaced by `?`, such as `SET user:1 ?` |
| `db.namespace` | the index of the selected database, when the client knows it |
| `db.operation.batch.size` | the number of commands in a pipeline or transaction |
| `db.stored_procedure.name` | the script or function of `EVALSHA` and `FCALL` |
| `server.address`, `server.port` | the server the client is configured with. The port is left off when it is 6379. |
| `error.type`, `db.response.status_code` | set when Redis replies with an error, or the client throws |

### Pipelines and transactions

A pipeline, or a `MULTI` transaction, is one span for the whole batch, not one per command. It is named `PIPELINE`
or `MULTI`, followed by the command when every command in it is the same, such as `PIPELINE SET`. A batch of one
command is reported as that command.

With phpredis and Relay, the commands queued after `multi()` or `pipeline()` are reported when `exec()` sends them.
A command the client does not queue, because it rejects its arguments, is left out of the batch.

With Predis, a pipeline is reported as `PIPELINE`. An atomic pipeline, `pipeline(['atomic' => true])`, and a
transaction, `transaction()`, are reported as `MULTI`:

- A transaction given a callback is one span that covers the callback, since Predis sends each command as the
  callback queues it. The span starts as `MULTI`, and is given its name, query text and batch size once the
  commands are known, so a sampler does not see them.
- A transaction whose commands are queued before `execute()` is one span for `execute()`. Predis 2 sends `MULTI`
  through the client when the first command is queued, which is a span of its own.
- A command that a transaction sends at once, before `multi()` in a check-and-set transaction, is not part of
  the batch. With Predis 3 it has no span.
- `discard()` drops the queued commands, and is not reported with Predis 3.

`Client::executeRaw()` is not reported.

Only the first 16 commands of a batch are read for its query text. The others are counted, for
`db.operation.batch.size`.

### Connections

The server and the database are read from the client before a command is sent, without connecting it. A phpredis or
Relay client that is given its server on construction connects when it sends its first command, and that command
has its `server.address`, `server.port` and `db.namespace` added once it has run.

With Predis, `db.namespace` is the database of the connection's parameters until the application sends `SELECT`,
and then the one it selected.

### Errors

A span is marked as failed when Redis replies with an error, whether the client throws it or returns it. A pipeline
that Predis returns errors from is reported with the first of them.

phpredis and Relay return `false` for an error, as they do for a key that does not exist, and keep the error until
`clearLastError()` is called. So a command is reported as failed when the client's last error changed while it ran.
A command that fails with the same error as the one before it is not: its span has no error. Clearing the error
before each command would catch it, and would also change what `getLastError()` returns to the application.

### Relay

Relay answers some reads from memory, without asking Redis. Those are reported like any other command, as the
application cannot tell them apart either.

The methods for a Redis module's commands are reported under the command's name: `ftSearch()` as `FT.SEARCH`,
`jsonGet()` as `JSON.GET`.

### Sensitive data

The conventions ask that query text is only collected when sensitive values are taken out of it, and that
`server.address` never carries credentials. This package follows both:

- **`db.query.text` never contains values.** The first argument is kept, as for most commands it is the key, and
  each later argument becomes `?`: `SET user:1 ?`. Field names are replaced as well, so `HMSET` is reported as
  `HMSET myhash ? ? ? ?`. Keys, fields and values that phpredis and Relay take as an array are read as the
  arguments they are sent as: `mSet(['k1' => 'v1'])` is reported as `MSET k1 ?`.
- **Commands that do not start with a key have every argument replaced.** These take a secret, a message or a
  script first: `ACL`, `AUTH`, `CONFIG`, `ECHO`, `EVAL`, `EVAL_RO`, `HELLO`, `MIGRATE` and `PING`.
- **Query text is limited in size.** A key is cut at 128 bytes, a command at 16 arguments, and a batch at 16
  commands.
- **Query text is UTF-8.** A key can be any bytes. One that is not UTF-8 is written as `?`, as is the name of a
  stored procedure, which is then left out of `db.stored_procedure.name`.
- **`server.address` is the host, or the path of the socket.** A scheme, a user and a password are removed.
- **The status of a failed span keeps Redis's error, without the input Redis quotes in it.**
  `ERR unknown command 'x'` is recorded as `ERR unknown command '?'`. The input can contain quotes of its own,
  so everything from the first quote of the error to the last is replaced.

- **An exception a client throws for such an error is recorded without that input as well.** Its message is
  recorded as the status is, and its stack trace is left out, as the trace starts with the message. Any other
  exception is recorded as it was thrown.

Keys are kept, so do not put secrets in key names.

## Configuration

The extension can be disabled via [runtime configuration](https://opentelemetry.io/docs/instrumentation/php/sdk/#configuration):

```shell
OTEL_PHP_DISABLED_INSTRUMENTATIONS=redis
```

To disable one client and keep the others, name the client instead: `phpredis`, `predis` or `relay`.

```shell
OTEL_PHP_DISABLED_INSTRUMENTATIONS=phpredis,relay
```

To leave `db.query.text` off the spans:

```shell
OTEL_PHP_INSTRUMENTATION_REDIS_CAPTURE_QUERY_TEXT=false
```

With [declarative configuration](https://opentelemetry.io/docs/languages/sdk-configuration/declarative-configuration/):

```yaml
instrumentation/development:
  php:
    redis:
      enabled: true
      capture_query_text: true
      disabled_clients: [phpredis, relay]
```

## A client built on another

One client can use another for its connection, as Predis does with Relay. Both clients' hooks then see the same
command. Only the outer client's span is created: a call on the client it sends its commands through is not
reported again.

A command of any other client is reported, as a child of the span around it. That is the case for a second client
used in the callback of a Predis transaction. A Predis connection to several servers, a cluster or replication,
does not say which of them use Relay, so every Relay command sent while it reports one is taken to be its own.

## Other frameworks' Redis spans

The Laravel instrumentation also creates a span for each Redis command Laravel sends. With both packages
installed, those commands are reported twice. To keep Laravel's spans alone, disable the client Laravel uses, as
described under [Configuration](#configuration).

## Adding a client

Each client has its own `Instrumentation`, the interface of the OpenTelemetry API, loaded through
[SPI](https://github.com/Nevay/spi). A package can cover another client the same way, with an instrumentation
of its own that reports through this package's `RedisTracer`:

```php
final class MyClientInstrumentation implements Instrumentation
{
    public function register(HookManagerInterface $hookManager, ConfigProperties $configuration, Context $context): void
    {
        $tracer = RedisTracer::create('myclient', $configuration, $context);
        if ($tracer === null) {
            return;
        }

        // Hook the client's methods, and report each call to the tracer.
    }
}
```

```php
ServiceLoader::register(Instrumentation::class, MyClientInstrumentation::class);
```

`RedisTracer::create()` is given the name the client is disabled by in configuration. It returns null when this
package or the client is disabled. The instrumentation describes each call as a `Command` or a `Batch`, with the
`Endpoint` it goes to, and hands it to the tracer. The tracer builds the span, so the new client's telemetry
matches the others'.

`RedisTracer::start()` is given the client the call is made on. It returns null when that client's own operation
is still being reported, or when a client built on it is reporting the command. Pass what it returns to
`RedisTracer::end()` either way. A client built on another names it in `sendsThrough`, so that its commands are
not reported twice.
