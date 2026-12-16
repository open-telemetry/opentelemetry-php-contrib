<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\PredisInstrumentation;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\Configuration;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Command\RawCommand;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Pipeline\Pipeline;
use Predis\Response\Error;
use Predis\Transaction\MultiExec;
use ReflectionClass;
use RuntimeException;

/**
 * What the Predis instrumentation registers, and what it does with input a real client does not give it. The integration tests cover the rest.
 */
final class PredisInstrumentationTest extends TestCase
{
    use TestState;

    private const EXECUTE = Client::class . '::executeCommand';
    private const PIPELINE = Pipeline::class . '::executePipeline';

    private RecordingHookManager $hooks;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHookManager();

        (new PredisInstrumentation())->register($this->hooks, new Configuration(), new Context(Globals::tracerProvider()));
    }

    public function test_it_registers_nothing_when_the_package_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new PredisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(enabled: false)), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_nothing_when_the_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new PredisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['predis'])), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_its_hooks_when_another_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new PredisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['phpredis'])), new Context());

        $this->assertNotSame([], $hooks->hooked());
    }

    public function test_it_hooks_commands_pipelines_and_transactions(): void
    {
        $this->assertSame([
            self::EXECUTE,
            self::PIPELINE,
            MultiExec::class . '::__construct',
            MultiExec::class . '::executeCommand',
            MultiExec::class . '::reset',
            MultiExec::class . '::discard',
            MultiExec::class . '::execute',
        ], $this->hooks->hooked());
    }

    public function test_a_transaction_whose_client_is_not_known_has_no_endpoint(): void
    {
        $transaction = (new ReflectionClass(MultiExec::class))->newInstanceWithoutConstructor();
        $method = MultiExec::class . '::execute';

        $this->hooks->pre($method, $transaction);
        $this->hooks->post($method, $transaction);

        $span = $this->span();
        $this->assertSame('MULTI', $span->getName());
        $this->assertFalse($span->getAttributes()->has('server.address'));
    }

    /**
     * A client can throw when it is asked for its connection: an aggregate connection that has no
     * node to give, for one.
     */
    public function test_a_transaction_whose_client_cannot_give_its_connection_has_no_endpoint(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('getConnection')->willThrowException(new RuntimeException('No connections available in the pool'));
        $transaction = (new ReflectionClass(MultiExec::class))->newInstanceWithoutConstructor();
        $queue = MultiExec::class . '::executeCommand';
        $execute = MultiExec::class . '::execute';

        $this->hooks->pre(MultiExec::class . '::__construct', $transaction, [$client]);
        $this->hooks->post($queue, $transaction, [new RawCommand('SET', ['a', '1'])], $transaction);
        $this->hooks->post($queue, $transaction, [new RawCommand('INCR', ['b'])], $transaction);
        $this->hooks->pre($execute, $transaction);
        $this->hooks->post($execute, $transaction, result: ['OK', 1]);

        $span = $this->span();
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame('SET a ?; INCR b', $span->getAttributes()->get('db.query.text'));
        $this->assertFalse($span->getAttributes()->has('server.address'));
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function test_the_end_of_a_transaction_that_was_not_started_is_ignored(): void
    {
        $transaction = (new ReflectionClass(MultiExec::class))->newInstanceWithoutConstructor();

        $this->hooks->post(MultiExec::class . '::execute', $transaction);

        $this->assertCount(0, $this->spanStorage);
    }

    public function test_a_command_a_transaction_sends_at_once_is_not_queued(): void
    {
        $transaction = (new ReflectionClass(MultiExec::class))->newInstanceWithoutConstructor();
        $queue = MultiExec::class . '::executeCommand';
        $execute = MultiExec::class . '::execute';

        $this->hooks->post($queue, $transaction, [new RawCommand('GET', ['watched'])], 'a value');
        $this->hooks->post($queue, $transaction, [new RawCommand('SET', ['a', '1'])], null, new RuntimeException('Aborted'));
        $this->hooks->post($queue, $transaction, ['not a command'], $transaction);
        $this->hooks->post($queue, $transaction, [new RawCommand('SET', ['b', '2'])], $transaction);
        $this->hooks->pre($execute, $transaction);
        $this->hooks->post($execute, $transaction);

        $span = $this->span();
        $this->assertSame('SET', $span->getName());
        $this->assertSame('SET b ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_call_without_a_command_is_ignored(): void
    {
        $client = $this->client($this->createStub(ConnectionInterface::class));

        $this->hooks->pre(self::EXECUTE, $client, ['not a command']);
        $this->hooks->post(self::EXECUTE, $client, ['not a command']);

        $this->assertCount(0, $this->spanStorage);
    }

    public function test_the_end_of_a_call_on_something_that_is_not_a_client_is_ignored(): void
    {
        $this->hooks->post(self::EXECUTE, 'not a client');

        $this->assertCount(0, $this->spanStorage);
    }

    public function test_a_pipeline_without_commands_to_read_is_ignored(): void
    {
        $pipeline = $this->createStub(Pipeline::class);

        $this->hooks->pre(self::PIPELINE, $pipeline, [$this->createStub(ConnectionInterface::class), 'not a queue']);
        $this->hooks->post(self::PIPELINE, $pipeline);

        $this->assertCount(0, $this->spanStorage);
    }

    /**
     * Predis calls `executeCommand()` from within itself: when Redis does not know the script of an
     * `EVALSHA`, it sends `EVAL` in its place.
     */
    public function test_a_call_within_a_call_does_not_end_the_one_around_it(): void
    {
        $client = $this->client($this->createStub(ConnectionInterface::class));

        $this->hooks->pre(self::EXECUTE, $client, [new RawCommand('EVALSHA', ['c0ffee', 0])]);
        $this->hooks->pre(self::EXECUTE, $client, [new RawCommand('EVAL', ['return 1', 0])]);
        $this->hooks->post(self::EXECUTE, $client);
        $this->assertCount(0, $this->spanStorage);

        $this->hooks->post(self::EXECUTE, $client, exception: new RuntimeException('The response could not be read'));

        $span = $this->span();
        $this->assertSame('EVALSHA', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
    }

    public function test_a_call_that_is_ignored_within_a_call_does_not_end_the_one_around_it(): void
    {
        $client = $this->client($this->createStub(ConnectionInterface::class));

        $this->hooks->pre(self::EXECUTE, $client, [new RawCommand('GET', ['key'])]);
        $this->hooks->pre(self::EXECUTE, $client, ['not a command']);
        $this->hooks->post(self::EXECUTE, $client, ['not a command']);
        $this->assertCount(0, $this->spanStorage);

        $this->hooks->post(self::EXECUTE, $client);
        $this->assertSame('GET', $this->span()->getName());
    }

    public function test_a_pipeline_is_reported_with_the_first_error_among_its_responses(): void
    {
        $pipeline = $this->createStub(Pipeline::class);
        $queued = [new RawCommand('SET', ['a', '1']), new RawCommand('INCR', ['text']), new RawCommand('GET', ['list'])];

        $this->hooks->pre(self::PIPELINE, $pipeline, [$this->createStub(ConnectionInterface::class), $queued]);
        $this->hooks->post(self::PIPELINE, $pipeline, result: [
            'OK',
            new Error('ERR value is not an integer or out of range'),
            new Error('WRONGTYPE Operation against a key holding the wrong kind of value'),
        ]);

        $span = $this->span();
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('error.type'));
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
    }

    public function test_a_pipeline_without_an_error_among_its_responses_is_not_an_error(): void
    {
        $pipeline = $this->createStub(Pipeline::class);

        $this->hooks->pre(self::PIPELINE, $pipeline, [$this->createStub(ConnectionInterface::class), [new RawCommand('GET', ['a'])]]);
        $this->hooks->post(self::PIPELINE, $pipeline, result: ['1']);

        $span = $this->span();
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        $this->assertFalse($span->getAttributes()->has('error.type'));
    }

    public function test_a_connection_to_more_than_one_server_has_no_endpoint(): void
    {
        $client = $this->client($this->createStub(ConnectionInterface::class));

        $this->hooks->pre(self::EXECUTE, $client, [new RawCommand('GET', ['key'])]);
        $this->hooks->post(self::EXECUTE, $client);

        $span = $this->span();
        $this->assertSame('GET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('server.address'));
    }

    public function test_a_connection_that_cannot_give_its_parameters_has_no_endpoint(): void
    {
        $connection = $this->createStub(NodeConnectionInterface::class);
        $connection->method('getParameters')->willThrowException(new RuntimeException('No parameters'));
        $client = $this->client($connection);

        $this->hooks->pre(self::EXECUTE, $client, [new RawCommand('GET', ['key'])]);
        $this->hooks->post(self::EXECUTE, $client);

        $span = $this->span();
        $this->assertSame('GET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('server.address'));
    }

    private function client(ConnectionInterface $connection): Client
    {
        $client = $this->createStub(Client::class);
        $client->method('getConnection')->willReturn($connection);

        return $client;
    }

    private function span(): ImmutableSpan
    {
        $this->assertCount(1, $this->spanStorage);
        $span = $this->spanStorage[0];
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
