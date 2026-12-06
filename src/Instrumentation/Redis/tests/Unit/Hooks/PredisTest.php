<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit\Hooks;

use OpenTelemetry\API\Globals;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Hooks\Predis;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisTracer;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Command\RawCommand;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Pipeline\Pipeline;
use RuntimeException;

/**
 * What the Predis hook does with input a real client does not give it. The integration tests cover the rest.
 */
final class PredisTest extends TestCase
{
    use TestState;

    private const EXECUTE = Client::class . '::executeCommand';
    private const PIPELINE = Pipeline::class . '::executePipeline';

    private RecordingHookManager $hooks;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHookManager();

        $configuration = new RedisConfiguration();
        (new Predis())->instrument(
            $configuration,
            $this->hooks,
            new RedisTracer(Globals::tracerProvider()->getTracer('test'), $configuration),
        );
    }

    public function test_it_hooks_commands_and_pipelines(): void
    {
        $this->assertSame([self::EXECUTE, self::PIPELINE], $this->hooks->hooked());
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
