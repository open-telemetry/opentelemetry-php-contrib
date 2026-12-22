<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\PredisInstrumentation;
use OpenTelemetry\Contrib\Instrumentation\Redis\RelayInstrumentation;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\Configuration;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Command\RawCommand;
use Predis\Connection\AggregateConnectionInterface;
use Relay\Relay as RelayClient;
use stdClass;

/**
 * What the Relay instrumentation registers, how it names commands, and what it does without a connection. The
 * integration tests cover the rest.
 */
#[RequiresPhpExtension('relay')]
final class RelayInstrumentationTest extends TestCase
{
    use TestState;

    private RecordingHookManager $hooks;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHookManager();

        (new RelayInstrumentation())->register($this->hooks, new Configuration(), new Context(Globals::tracerProvider()));
    }

    public function test_it_registers_nothing_when_the_package_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new RelayInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(enabled: false)), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_nothing_when_the_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new RelayInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['relay'])), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_its_hooks_when_another_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new RelayInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['phpredis'])), new Context());

        $this->assertNotSame([], $hooks->hooked());
    }

    /**
     * A Predis connection to several servers does not say which of them use Relay.
     */
    public function test_a_command_predis_sends_to_several_servers_covers_those_of_relay(): void
    {
        $predis = new RecordingHookManager();
        (new PredisInstrumentation())->register($predis, new Configuration(), new Context(Globals::tracerProvider()));
        $client = $this->createStub(Client::class);
        $client->method('getConnection')->willReturn($this->createStub(AggregateConnectionInterface::class));
        $relay = new RelayClient();

        $predis->pre(Client::class . '::executeCommand', $client, [new RawCommand('GET', ['key'])]);
        $this->hooks->pre(RelayClient::class . '::get', $relay, ['key']);
        $this->hooks->post(RelayClient::class . '::get', $relay, ['key']);
        $predis->post(Client::class . '::executeCommand', $client);

        $this->assertCount(1, $this->spanStorage);
        $span = $this->spanStorage[0];
        $this->assertInstanceOf(ImmutableSpan::class, $span);
        $this->assertSame(Client::class . '::executeCommand', $span->getAttributes()->get('code.function.name'));
    }

    public function test_it_hooks_the_commands_of_the_extension(): void
    {
        foreach (['get', 'set', 'hgetall', 'rawCommand', 'ftSearch', 'jsonGet', 'exec', 'discard'] as $command) {
            $this->assertTrue($this->hooks->has(RelayClient::class . '::' . $command), $command);
        }
    }

    public function test_it_does_not_hook_what_is_not_a_command(): void
    {
        $notCommands = [
            'connect', 'getHost', 'getMode', 'subscribe', '_prefix', '__construct',
            // Relay's own.
            'addAllowPatterns', 'addIgnorePatterns', 'bytes', 'clearBytes', 'dispatchEvents', 'endpointId', 'getBytes',
            'idleTime', 'isTracked', 'listen', 'onFlushed', 'onInvalidated', 'option', 'pclose', 'readTimeout',
            'reconnect', 'socketId', 'timeout',
            // Static.
            'stats', 'license',
        ];

        foreach ($notCommands as $method) {
            $this->assertTrue(method_exists(RelayClient::class, $method), $method . ' is no longer a method of Relay');
            $this->assertFalse($this->hooks->has(RelayClient::class . '::' . $method), $method);
        }
    }

    #[DataProvider('commandNames')]
    public function test_a_method_is_reported_as_the_command_it_sends(string $method, string $command): void
    {
        $relay = new stdClass();

        $this->hooks->pre(RelayClient::class . '::' . $method, $relay, ['key']);
        $this->hooks->post(RelayClient::class . '::' . $method, $relay, ['key']);

        $this->assertSame($command, $this->span()->getName());
    }

    public static function commandNames(): iterable
    {
        yield 'a command' => ['get', 'GET'];
        yield 'a search command' => ['ftSearch', 'FT.SEARCH'];
        yield 'a search command of two words' => ['ftAliasAdd', 'FT.ALIASADD'];
        yield 'a JSON command' => ['jsonGet', 'JSON.GET'];
        yield 'a JSON command of three words' => ['jsonNumIncrBy', 'JSON.NUMINCRBY'];
        yield 'a count-min sketch command' => ['cmsInfo', 'CMS.INFO'];
        yield 'a method with a name of its own' => ['getWithMeta', 'GET'];
    }

    public function test_a_client_that_is_not_connected_has_no_endpoint(): void
    {
        $relay = new RelayClient();

        $this->hooks->pre(RelayClient::class . '::get', $relay, ['key']);
        $this->hooks->post(RelayClient::class . '::get', $relay, ['key']);

        $span = $this->span();
        $this->assertSame('GET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('server.address'));
    }

    private function span(): ImmutableSpan
    {
        $this->assertCount(1, $this->spanStorage);
        $span = $this->spanStorage[0];
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
