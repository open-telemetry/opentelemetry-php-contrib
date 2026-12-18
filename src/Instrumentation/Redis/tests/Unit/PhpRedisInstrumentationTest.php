<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\PhpRedisInstrumentation;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\Configuration;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Redis;
use stdClass;

/**
 * What the phpredis instrumentation registers, and what it does without a connection. The integration tests cover the rest.
 */
#[RequiresPhpExtension('redis')]
final class PhpRedisInstrumentationTest extends TestCase
{
    use TestState;

    private RecordingHookManager $hooks;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHookManager();

        (new PhpRedisInstrumentation())->register($this->hooks, new Configuration(), new Context(Globals::tracerProvider()));
    }

    public function test_it_registers_nothing_when_the_package_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new PhpRedisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(enabled: false)), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_nothing_when_the_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new PhpRedisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['phpredis'])), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_its_hooks_when_another_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new PhpRedisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['relay'])), new Context());

        $this->assertNotSame([], $hooks->hooked());
    }

    public function test_it_hooks_the_commands_of_the_extension(): void
    {
        // multi() and pipeline() are hooked for the queue they start, and are not reported.
        foreach (['get', 'set', 'hGetAll', 'rawcommand', 'exec', 'discard', 'multi', 'pipeline'] as $command) {
            $this->assertTrue($this->hooks->has(Redis::class . '::' . $command), $command);
        }
        foreach (['connect', 'getHost', 'getMode', 'subscribe', '_prefix', '__construct'] as $other) {
            $this->assertFalse($this->hooks->has(Redis::class . '::' . $other), $other);
        }
    }

    public function test_a_client_that_is_not_connected_has_no_endpoint(): void
    {
        // From 6.0 a new client has an address, the default one, and connects to it when it is
        // asked for its host. Nothing listens on the port it is given here.
        $redis = version_compare((string) phpversion('redis'), '6.0', '>=')
            ? new Redis(['host' => '127.0.0.1', 'port' => 1])
            : new Redis();

        $this->hooks->pre(Redis::class . '::get', $redis, ['key']);
        $this->hooks->post(Redis::class . '::get', $redis, ['key']);

        $span = $this->span();
        $this->assertSame('GET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('server.address'));
        $this->assertFalse($span->getAttributes()->has('db.namespace'));
    }

    public function test_something_that_is_not_the_client_has_no_endpoint(): void
    {
        $other = new stdClass();

        $this->hooks->pre(Redis::class . '::get', $other, ['key']);
        $this->hooks->post(Redis::class . '::get', $other, ['key']);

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
