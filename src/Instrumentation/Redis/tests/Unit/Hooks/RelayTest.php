<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit\Hooks;

use OpenTelemetry\API\Globals;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\Hooks\Relay;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisTracer;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Relay\Relay as RelayClient;
use stdClass;

/**
 * What the Relay hook registers, how it names commands, and what it does without a connection. The
 * integration tests cover the rest.
 */
#[RequiresPhpExtension('relay')]
final class RelayTest extends TestCase
{
    use TestState;

    private RecordingHookManager $hooks;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHookManager();

        $configuration = new RedisConfiguration();
        (new Relay())->instrument(
            $configuration,
            $this->hooks,
            new RedisTracer(Globals::tracerProvider()->getTracer('test'), $configuration),
        );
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
            'connect', 'getHost', 'getMode', 'multi', 'pipeline', 'subscribe', '_prefix', '__construct',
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
