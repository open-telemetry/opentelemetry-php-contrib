[![Releases](https://img.shields.io/badge/releases-purple)](https://github.com/opentelemetry-php/contrib-test-utils/releases)
[![Issues](https://img.shields.io/badge/issues-pink)](https://github.com/open-telemetry/opentelemetry-php/issues)
[![Source](https://img.shields.io/badge/source-contrib-green)](https://github.com/open-telemetry/opentelemetry-php-contrib/tree/main/src/Utils/Test)
[![Mirror](https://img.shields.io/badge/mirror-opentelemetry--php--contrib-blue)](https://github.com/opentelemetry-php/contrib-test-utils)
[![Latest Version](http://poser.pugx.org/open-telemetry/test-utils/v/unstable)](https://packagist.org/packages/open-telemetry/test-utils/)
[![Stable](http://poser.pugx.org/open-telemetry/test-utils/v/stable)](https://packagist.org/packages/open-telemetry/test-utils/)
<!-- package-badges:start -->
[![CI](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-utils-test.yml/badge.svg?branch=main)](https://github.com/open-telemetry/opentelemetry-php-contrib/actions/workflows/project-utils-test.yml?query=branch%3Amain)
[![Coverage](https://codecov.io/gh/open-telemetry/opentelemetry-php-contrib/branch/main/graph/badge.svg?flag=Utils%2FTest)](https://app.codecov.io/gh/open-telemetry/opentelemetry-php-contrib?flags%5B0%5D=Utils%2FTest)
<!-- package-badges:end -->

This is a read-only subtree split of https://github.com/open-telemetry/opentelemetry-php-contrib.

# OpenTelemetry Test Utilities

This package provides testing utilities for OpenTelemetry PHP instrumentations. It includes tools to help test and validate trace structures, span relationships, and other OpenTelemetry-specific functionality.

## Features

### TraceStructureAssertionTrait

The `TraceStructureAssertionTrait` provides methods to assess if spans match an expected trace structure. It's particularly useful for testing complex trace hierarchies and relationships between spans.

Key features:
- Support for hierarchical span relationships
- Verification of span names, kinds, attributes, events, and status
- Flexible matching with strict and non-strict modes
- Support for PHPUnit matchers/constraints for more flexible assertions
- Detailed error messages for failed assertions
- Two interfaces: array-based and fluent

### In-memory SDK

To test what the SDK exports, load it with in-memory exporters before the tests run. Spans, metrics and
logs are then exported at once, and tests read them from
`OpenTelemetry\SDK\Common\Export\InMemoryStorageManager`. Instrumentations registered through SPI are loaded
by the SDK autoloader as they are in an application.

With PHPUnit 10 or higher, register the extension in `phpunit.xml.dist`:

```xml
<extensions>
  <bootstrap class="OpenTelemetry\TestUtils\PHPUnit\Extension"/>
</extensions>
```

The extension also empties the in-memory storage after each test, so one test never sees what another
exported.

The SDK is loaded with these environment variables. Set any other `OTEL_*` variable in the `<php>` section
of `phpunit.xml.dist`.

| Variable | Value |
|---|---|
| `OTEL_TRACES_EXPORTER` | `memory` |
| `OTEL_METRICS_EXPORTER` | `memory` |
| `OTEL_LOGS_EXPORTER` | `memory` |
| `OTEL_PHP_TRACES_PROCESSOR` | `simple` |
| `OTEL_PHP_LOGS_PROCESSOR` | `simple` |
| `OTEL_PHP_AUTOLOAD_ENABLED` | `true` |

The extension takes these parameters:

| Parameter | Effect |
|---|---|
| one of the variables above | The value to use in place of the default |
| `resetStorage` | `false` keeps what was exported from one test to the next. Defaults to `true` |

```xml
<extensions>
  <bootstrap class="OpenTelemetry\TestUtils\PHPUnit\Extension">
    <parameter name="OTEL_PHP_TRACES_PROCESSOR" value="batch"/>
    <parameter name="resetStorage" value="false"/>
  </bootstrap>
</extensions>
```

With PHPUnit 9, or when you can't use the extension, set the bootstrap file instead. It loads the SDK the
same way, always with the values above, but doesn't empty the storage, and takes no parameters:

```xml
<phpunit bootstrap="vendor/open-telemetry/test-utils/bootstrap-phpunit.php">
```

PHPUnit 10 calls data providers before it loads extensions. PHPUnit 11 and higher load extensions first.
If a data provider uses the SDK and you run PHPUnit 10, set the bootstrap file as well as the extension.

The SDK is loaded once, by whichever comes first. With both set, that is the bootstrap file, with the values
above, and the extension then only empties the storage. Its variable parameters cannot take effect any more,
so the extension fails with a message when one of them asks for a different value.

### TestState

The `TestState` trait gives a test class the `$spanStorage`, `$metricsStorage` and `$logStorage`
properties, and `setEnvironmentVariable()`, which sets an environment variable for one test and restores
it afterwards. It also empties the storage after each test, for test suites that use the bootstrap file.

## Requirements

* PHP 8.1 or higher
* OpenTelemetry SDK and API (for testing)
* PHPUnit 9.5 or higher. The PHPUnit extension and `TestState` need PHPUnit 10 or higher. This package's own
  tests run on PHPUnit 10 and 11, so the trait and the bootstrap file are no longer tested on PHPUnit 9

## Usage

### TraceStructureAssertionTrait

Add the trait to your test class:

```php
use OpenTelemetry\TestUtils\TraceStructureAssertionTrait;
use PHPUnit\Framework\TestCase;

class MyTest extends TestCase
{
    use TraceStructureAssertionTrait;

    // Your test methods...
}
```

#### Array-Based Interface

Use the `assertTraceStructure` method to verify trace structures using an array-based approach:

```php
public function testTraceStructure(): void
{
    // Create spans using the OpenTelemetry SDK
    // ...

    // Define the expected structure
    $expectedStructure = [
        [
            'name' => 'root-span',
            'kind' => SpanKind::KIND_SERVER,
            'children' => [
                [
                    'name' => 'child-span',
                    'kind' => SpanKind::KIND_INTERNAL,
                    'attributes' => [
                        'attribute.one' => 'value1',
                        'attribute.two' => 42,
                    ],
                    'events' => [
                        [
                            'name' => 'event.processed',
                            'attributes' => [
                                'processed.id' => 'abc123',
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'another-child-span',
                    'kind' => SpanKind::KIND_CLIENT,
                    'status' => [
                        'code' => StatusCode::STATUS_ERROR,
                        'description' => 'Something went wrong',
                    ],
                ],
            ],
        ],
    ];

    // Assert the trace structure
    $this->assertTraceStructure($spans, $expectedStructure);
}
```

The `assertTraceStructure` method takes the following parameters:
- `$spans`: An array or ArrayObject of spans (typically from an InMemoryExporter)
- `$expectedStructure`: An array defining the expected structure of the trace
- `$strict` (optional): Whether to perform strict matching (all attributes must match)

#### Fluent Interface

Use the `assertTrace` method to verify trace structures using a fluent, chainable interface:

```php
public function testTraceStructure(): void
{
    // Create spans using the OpenTelemetry SDK
    // ...

    // Assert the trace structure using the fluent interface
    $this->assertTrace($spans)
        ->hasRootSpan('root-span')
            ->withKind(SpanKind::KIND_SERVER)
            ->hasChild('child-span')
                ->withKind(SpanKind::KIND_INTERNAL)
                ->withAttribute('attribute.one', 'value1')
                ->withAttribute('attribute.two', 42)
                ->hasEvent('event.processed')
                    ->withAttribute('processed.id', 'abc123')
                ->end()
            ->end()
            ->hasChild('another-child-span')
                ->withKind(SpanKind::KIND_CLIENT)
                ->withStatus(StatusCode::STATUS_ERROR, 'Something went wrong')
            ->end()
        ->end();
}
```

The fluent interface provides the following methods:

**TraceAssertion:**
- `hasRootSpan(string|Constraint $name)`: Assert that the trace has a root span with the given name
- `hasRootSpans(int $count)`: Assert that the trace has the expected number of root spans
- `inStrictMode()`: Enable strict mode for all assertions

**SpanAssertion:**
- `withKind(int|Constraint $kind)`: Assert that the span has the expected kind
- `withAttribute(string $key, mixed|Constraint $value)`: Assert that the span has an attribute with the expected key and value
- `withAttributes(array $attributes)`: Assert that the span has the expected attributes
- `withStatus(int|Constraint $code, string|Constraint|null $description = null)`: Assert that the span has the expected status
- `hasEvent(string|Constraint $name)`: Assert that the span has an event with the expected name
- `hasChild(string|Constraint $name)`: Assert that the span has a child span with the expected name
- `hasChildren(int $count)`: Assert that the span has the expected number of children
- `end()`: Return to the parent assertion

**SpanEventAssertion:**
- `withAttribute(string $key, mixed|Constraint $value)`: Assert that the event has an attribute with the expected key and value
- `withAttributes(array $attributes)`: Assert that the event has the expected attributes
- `end()`: Return to the parent span assertion

### Using PHPUnit Matchers

You can use PHPUnit constraints/matchers for more flexible assertions with both interfaces:

#### Array-Based Interface with Matchers

```php
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\Constraint\IsIdentical;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\Constraint\RegularExpression;
use PHPUnit\Framework\Constraint\StringContains;

// Define the expected structure with matchers
$expectedStructure = [
    [
        'name' => 'root-span',
        'kind' => new IsIdentical(SpanKind::KIND_SERVER),
        'attributes' => [
            'string.attribute' => new StringContains('World'),
            'numeric.attribute' => new Callback(function ($value) {
                return $value > 40 || $value === 42;
            }),
            'boolean.attribute' => new IsType('boolean'),
            'array.attribute' => new Callback(function ($value) {
                return is_array($value) && count($value) === 3 && in_array('b', $value);
            }),
        ],
        'children' => [
            [
                'name' => new RegularExpression('/child-span-\d+/'),
                'kind' => SpanKind::KIND_INTERNAL,
                'attributes' => [
                    'timestamp' => new IsType('integer'),
                ],
                'events' => [
                    [
                        'name' => 'process.start',
                        'attributes' => [
                            'process.id' => new IsType('integer'),
                            'process.name' => new StringContains('process'),
                        ],
                    ],
                ],
            ],
        ],
    ],
];

// Assert the trace structure with matchers
$this->assertTraceStructure($spans, $expectedStructure);
```

#### Fluent Interface with Matchers

```php
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\Constraint\IsIdentical;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\Constraint\RegularExpression;
use PHPUnit\Framework\Constraint\StringContains;

// Assert the trace structure using the fluent interface with matchers
$this->assertTrace($spans)
    ->hasRootSpan('root-span')
        ->withKind(new IsIdentical(SpanKind::KIND_SERVER))
        ->withAttribute('string.attribute', new StringContains('World'))
        ->withAttribute('numeric.attribute', new Callback(function ($value) {
            return $value > 40 || $value === 42;
        }))
        ->withAttribute('boolean.attribute', new IsType('boolean'))
        ->withAttribute('array.attribute', new Callback(function ($value) {
            return is_array($value) && count($value) === 3 && in_array('b', $value);
        }))
        ->hasChild(new RegularExpression('/child-span-\d+/'))
            ->withKind(SpanKind::KIND_INTERNAL)
            ->withAttribute('timestamp', new IsType('integer'))
            ->hasEvent('process.start')
                ->withAttribute('process.id', new IsType('integer'))
                ->withAttribute('process.name', new StringContains('process'))
            ->end()
        ->end()
    ->end();
```

Supported PHPUnit matchers include:
- `StringContains` for partial string matching
- `RegularExpression` for pattern matching
- `IsIdentical` for strict equality
- `IsEqual` for loose equality
- `IsType` for type checking
- `Callback` for custom validation logic

## Installation via composer

```bash
$ composer require --dev open-telemetry/test-utils
```

## Installing dependencies and executing tests

From the Test Utils subdirectory:

```bash
$ composer install
$ ./vendor/bin/phpunit tests
```
