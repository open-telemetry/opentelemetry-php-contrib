<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use ArrayObject;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Contrib\Instrumentation\Redis\Batch;
use OpenTelemetry\Contrib\Instrumentation\Redis\Command;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Endpoint;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisTracer;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\Configuration;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/redis.md
 */
final class RedisTracerTest extends TestCase
{
    use TestState;

    public function test_a_tracer_is_created_with_the_scope_of_the_package(): void
    {
        $tracer = RedisTracer::create('predis', new Configuration(), new Context(Globals::tracerProvider()));

        $this->assertNotNull($tracer);
        $tracer->end($tracer->start(new stdClass(), new Command('ping')));

        $scope = $this->span()->getInstrumentationScope();
        $this->assertSame('io.opentelemetry.contrib.php.redis', $scope->getName());
        $this->assertSame('https://opentelemetry.io/schemas/1.45.0', $scope->getSchemaUrl());
    }

    public function test_a_tracer_is_created_without_configuration(): void
    {
        $this->assertNotNull(RedisTracer::create('predis', new Configuration(null), new Context()));
    }

    public function test_a_tracer_follows_the_configuration(): void
    {
        $configuration = new Configuration(new RedisConfiguration(captureQueryText: false));
        $tracer = RedisTracer::create('predis', $configuration, new Context(Globals::tracerProvider()));

        $this->assertNotNull($tracer);
        $tracer->end($tracer->start(new stdClass(), new Command('get', ['key'])));

        $this->assertFalse($this->span()->getAttributes()->has('db.query.text'));
    }

    public function test_no_tracer_is_created_when_the_package_is_disabled(): void
    {
        $configuration = new Configuration(new RedisConfiguration(enabled: false));

        $this->assertNull(RedisTracer::create('predis', $configuration, new Context()));
    }

    public function test_no_tracer_is_created_for_a_client_that_is_disabled(): void
    {
        $configuration = new Configuration(new RedisConfiguration(disabledClients: ['predis']));

        $this->assertNull(RedisTracer::create('predis', $configuration, new Context()));
        $this->assertNotNull(RedisTracer::create('relay', $configuration, new Context()));
    }

    public function test_a_command_span(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(
            new stdClass(),
            new Command('hmset', ['hash', 'field', 'value']),
            new Endpoint('redis.example.com', 6380, '2'),
            'Client::hmset',
            '/app/index.php',
            12,
        ));

        $span = $this->span();
        $this->assertSame('HMSET', $span->getName());
        $this->assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        $this->assertSame([
            'db.system.name' => 'redis',
            'db.operation.name' => 'HMSET',
            'db.query.text' => 'HMSET hash ? ?',
            'db.namespace' => '2',
            'server.address' => 'redis.example.com',
            'server.port' => 6380,
            'code.function.name' => 'Client::hmset',
            'code.file.path' => '/app/index.php',
            'code.line.number' => 12,
        ], $span->getAttributes()->toArray());
    }

    public function test_the_default_port_is_left_off(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('ping'), new Endpoint('localhost', 6379)));

        $attributes = $this->span()->getAttributes();
        $this->assertSame('localhost', $attributes->get('server.address'));
        $this->assertFalse($attributes->has('server.port'));
    }

    public function test_a_span_without_an_endpoint(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('ping')));

        $this->assertSame([
            'db.system.name' => 'redis',
            'db.operation.name' => 'PING',
            'db.query.text' => 'PING',
        ], $this->span()->getAttributes()->toArray());
    }

    public function test_a_batch_span(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Batch(Batch::PIPELINE, [new Command('set', ['a', '1']), new Command('get', ['a'])])));

        $span = $this->span();
        $this->assertSame('PIPELINE', $span->getName());
        $this->assertSame('PIPELINE', $span->getAttributes()->get('db.operation.name'));
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; GET a', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_script_span_names_the_script(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('fcall', ['getCustomer', 0])));

        $this->assertSame('getCustomer', $this->span()->getAttributes()->get('db.stored_procedure.name'));
    }

    public function test_query_text_can_be_turned_off(): void
    {
        $tracer = $this->tracer(new RedisConfiguration(captureQueryText: false));

        $tracer->end($tracer->start(new stdClass(), new Command('get', ['key'])));

        $this->assertFalse($this->span()->getAttributes()->has('db.query.text'));
    }

    public function test_an_error_reply(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('incr', ['key'])), null, 'WRONGTYPE Operation against a key holding the wrong kind of value');

        $span = $this->span();
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('WRONGTYPE Operation against a key holding the wrong kind of value', $span->getStatus()->getDescription());
        $this->assertSame('WRONGTYPE', $span->getAttributes()->get('db.response.status_code'));
        $this->assertSame('WRONGTYPE', $span->getAttributes()->get('error.type'));
        $this->assertCount(0, $span->getEvents());
    }

    public function test_input_quoted_in_an_error_reply_is_redacted(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('nope', ['hunter2'])), null, "ERR unknown command 'nope', with args beginning with: 'hunter2' ");

        $span = $this->span();
        $this->assertSame("ERR unknown command '?' ", $span->getStatus()->getDescription());
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
    }

    #[DataProvider('quotedInput')]
    public function test_quoted_input_is_redacted_whatever_it_contains(string $error, string $expected): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('nope')), null, $error);

        $this->assertSame($expected, $this->span()->getStatus()->getDescription());
    }

    public static function quotedInput(): iterable
    {
        yield 'a quote within the input' => ["ERR unknown command 'customer's hunter2', with args", "ERR unknown command '?', with args"];
        yield 'backticks' => ['ERR unknown command `nope`, with args beginning with: `hunter2`, ', "ERR unknown command '?', "];
        yield 'a backtick within quoted input' => ["ERR unknown subcommand 'hunter`2'. Try HELP.", "ERR unknown subcommand '?'. Try HELP."];
        yield 'a quote within input in backticks' => ["ERR unknown command `it's`, with args beginning with: `hunter2`", "ERR unknown command '?'"];
        yield 'input over several lines' => ["ERR unknown command 'a\nb'", "ERR unknown command '?'"];
        yield 'no input' => ['ERR value is not an integer or out of range', 'ERR value is not an integer or out of range'];
    }

    public function test_an_endpoint_only_known_at_the_end_is_reported(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('get', ['key'])), null, null, new Endpoint('redis.example.com', 6380, '2'));

        $span = $this->span();
        $this->assertSame('redis.example.com', $span->getAttributes()->get('server.address'));
        $this->assertSame(6380, $span->getAttributes()->get('server.port'));
        $this->assertSame('2', $span->getAttributes()->get('db.namespace'));
    }

    public function test_a_started_span_is_recording(): void
    {
        $tracer = $this->tracer();
        $scope = $tracer->start(new stdClass(), new Command('ping'));

        $this->assertTrue($tracer->isRecording($scope));
        $this->assertFalse($tracer->isRecording(null));

        $tracer->end($scope);
    }

    public function test_the_address_carries_no_credentials(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('ping'), new Endpoint('tls://user:hunter2@redis.example.com', 6380)));

        $this->assertSame('redis.example.com', $this->span()->getAttributes()->get('server.address'));
    }

    public function test_a_command_sent_through_another_client_is_not_reported_again(): void
    {
        $tracer = $this->tracer();
        $client = new stdClass();
        $connection = new stdClass();

        // A client built on another: both hooks see the command, and the outer one is kept.
        $outer = $tracer->start($client, new Command('get', ['key']), new Endpoint('outer.example.com'), sendsThrough: [$connection]);
        $inner = $tracer->start($connection, new Command('rawcommand', ['get', 'key']), new Endpoint('inner.example.com'));
        $this->assertNotNull($outer);
        $this->assertNull($inner);
        $tracer->end($outer);

        $span = $this->span();
        $this->assertSame('GET', $span->getName());
        $this->assertSame('outer.example.com', $span->getAttributes()->get('server.address'));
    }

    public function test_a_call_on_the_client_that_is_being_reported_is_not_reported_again(): void
    {
        $tracer = $this->tracer();
        $client = new stdClass();

        $outer = $tracer->start($client, new Batch(Batch::MULTI, []));
        $this->assertNull($tracer->start($client, new Command('exec')));
        $tracer->end($outer);

        $this->assertCount(1, $this->spanStorage);
    }

    public function test_a_command_of_another_client_inside_an_operation_is_reported(): void
    {
        $tracer = $this->tracer();
        $client = new stdClass();
        $connection = new stdClass();
        $other = new stdClass();

        // An application uses a second client in the callback of a transaction.
        $outer = $tracer->start($client, new Batch(Batch::MULTI, []), sendsThrough: [$connection]);
        $inner = $tracer->start($other, new Command('incr', ['counter']));
        $this->assertNotNull($inner);
        // The first client is still being reported while the second is.
        $this->assertNull($tracer->start($client, new Command('exec')));
        $this->assertNull($tracer->start($connection, new Command('exec')));
        $tracer->end($inner);
        $tracer->end($outer);

        $this->assertCount(2, $this->spanStorage);
        $command = $this->spanStorage[0];
        $transaction = $this->spanStorage[1];
        $this->assertInstanceOf(ImmutableSpan::class, $command);
        $this->assertInstanceOf(ImmutableSpan::class, $transaction);
        $this->assertSame('INCR', $command->getName());
        $this->assertSame($transaction->getSpanId(), $command->getParentSpanId());
    }

    public function test_a_class_stands_for_all_its_instances(): void
    {
        $tracer = $this->tracer();

        $outer = $tracer->start(new stdClass(), new Command('get', ['key']), sendsThrough: [ArrayObject::class]);
        $this->assertNull($tracer->start(new ArrayObject(), new Command('get', ['key'])));
        $this->assertNotNull($inner = $tracer->start(new stdClass(), new Command('get', ['key'])));
        $tracer->end($inner);
        $tracer->end($outer);
    }

    public function test_ending_what_was_not_started_does_nothing(): void
    {
        $this->tracer()->end(null);

        $this->assertCount(0, $this->spanStorage);
    }

    public function test_describing_what_was_not_started_does_nothing(): void
    {
        $tracer = $this->tracer();

        $tracer->describe(null, new Command('get', ['key']));
        $this->assertFalse($tracer->isRecording(null));

        $this->assertCount(0, $this->spanStorage);
    }

    public function test_a_command_after_another_is_reported(): void
    {
        $tracer = $this->tracer();

        $first = $tracer->start(new stdClass(), new Command('get', ['a']));
        $this->assertNotNull($first);
        $tracer->end($first);
        $second = $tracer->start(new stdClass(), new Command('get', ['b']));
        $this->assertNotNull($second);
        $tracer->end($second);

        $this->assertCount(2, $this->spanStorage);
    }

    public function test_an_exception_with_an_error_reply(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('incr', ['key'])), new RuntimeException('ERR value is not an integer or out of range'));

        $span = $this->span();
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
        $this->assertSame(RuntimeException::class, $span->getAttributes()->get('error.type'));
        $this->assertCount(1, $span->getEvents());
    }

    public function test_an_exception_is_recorded_as_it_was_thrown(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('incr', ['key'])), new RuntimeException('ERR value is not an integer or out of range'));

        $event = $this->span()->getEvents()[0];
        $this->assertSame('exception', $event->getName());
        $this->assertSame('ERR value is not an integer or out of range', $event->getAttributes()->get('exception.message'));
        $this->assertTrue($event->getAttributes()->has('exception.stacktrace'));
    }

    public function test_input_quoted_in_the_message_of_an_exception_is_redacted(): void
    {
        $tracer = $this->tracer();

        $tracer->end(
            $tracer->start(new stdClass(), new Command('foo', ['password123'])),
            new RuntimeException("ERR unknown command 'FOO', with args beginning with: 'password123'"),
        );

        $span = $this->span();
        $this->assertSame("ERR unknown command '?'", $span->getStatus()->getDescription());
        $this->assertCount(1, $span->getEvents());
        $event = $span->getEvents()[0];
        $this->assertSame('exception', $event->getName());
        $this->assertSame(RuntimeException::class, $event->getAttributes()->get('exception.type'));
        $this->assertSame("ERR unknown command '?'", $event->getAttributes()->get('exception.message'));
        // The stack trace starts with the message.
        $this->assertFalse($event->getAttributes()->has('exception.stacktrace'));
    }

    public function test_an_exception_that_is_not_a_reply(): void
    {
        $tracer = $this->tracer();

        $tracer->end($tracer->start(new stdClass(), new Command('get', ['key'])), new RuntimeException('Connection refused'));

        $span = $this->span();
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertFalse($span->getAttributes()->has('db.response.status_code'));
        $this->assertSame(RuntimeException::class, $span->getAttributes()->get('error.type'));
    }

    private function tracer(RedisConfiguration $configuration = new RedisConfiguration()): RedisTracer
    {
        return new RedisTracer(Globals::tracerProvider()->getTracer('test'), $configuration);
    }

    private function span(): ImmutableSpan
    {
        $this->assertCount(1, $this->spanStorage);
        $span = $this->spanStorage[0];
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
