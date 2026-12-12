<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\Configuration;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\FakeRedis;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\FakeRedisInstrumentation;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\TestCase;

/**
 * The instrumentation of a client with the API of phpredis, on a client that needs no extension.
 */
final class PhpRedisApiInstrumentationTest extends TestCase
{
    use TestState;

    private RecordingHookManager $hooks;
    private FakeRedis $redis;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHookManager();
        $this->redis = new FakeRedis();

        (new FakeRedisInstrumentation())->register($this->hooks, new Configuration(), new Context(Globals::tracerProvider()));
    }

    public function test_it_registers_nothing_when_the_package_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new FakeRedisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(enabled: false)), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_nothing_when_the_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new FakeRedisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['fake'])), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    public function test_it_registers_its_hooks_when_another_client_is_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new FakeRedisInstrumentation())->register($hooks, new Configuration(new RedisConfiguration(disabledClients: ['predis'])), new Context());

        $this->assertNotSame([], $hooks->hooked());
    }

    public function test_it_registers_its_hooks_without_configuration(): void
    {
        $hooks = new RecordingHookManager();

        (new FakeRedisInstrumentation())->register($hooks, new Configuration(null), new Context());

        $this->assertNotSame([], $hooks->hooked());
    }

    public function test_the_command_methods_are_hooked(): void
    {
        $hooked = $this->hooks->hooked();
        sort($hooked);

        $this->assertSame([
            FakeRedis::class . '::delete',
            FakeRedis::class . '::discard',
            FakeRedis::class . '::exec',
            FakeRedis::class . '::get',
            FakeRedis::class . '::rawCommand',
            FakeRedis::class . '::set',
        ], $hooked);
    }

    public function test_a_command(): void
    {
        $this->call('set', ['greeting', 'hello']);

        $span = $this->span(0);
        $this->assertSame('SET', $span->getName());
        $this->assertSame('SET greeting ?', $span->getAttributes()->get('db.query.text'));
        $this->assertSame('fake.example.com', $span->getAttributes()->get('server.address'));
        $this->assertSame(6380, $span->getAttributes()->get('server.port'));
        $this->assertSame('1', $span->getAttributes()->get('db.namespace'));
        $this->assertSame(FakeRedis::class . '::set', $span->getAttributes()->get('code.function.name'));
    }

    public function test_a_method_named_differently_from_its_command(): void
    {
        $this->call('delete', ['greeting']);

        $this->assertSame('DEL', $this->span(0)->getName());
    }

    public function test_a_raw_command_is_named_by_its_first_argument(): void
    {
        $this->call('rawCommand', ['set', 'greeting', 'hello']);

        $span = $this->span(0);
        $this->assertSame('SET', $span->getName());
        $this->assertSame('SET greeting ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_raw_command_without_a_name_is_unknown(): void
    {
        $this->call('rawCommand', [42]);

        $this->assertSame('UNKNOWN', $this->span(0)->getName());
    }

    public function test_commands_queued_in_a_pipeline_are_one_batch(): void
    {
        $this->redis->mode = 2;
        $this->call('set', ['a', '1']);
        $this->call('set', ['b', '2']);
        $this->assertCount(0, $this->spanStorage);

        $this->call('exec');

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
    }

    public function test_commands_queued_in_a_transaction_are_one_batch(): void
    {
        $this->redis->mode = 1;
        $this->call('set', ['a', '1']);
        $this->call('get', ['a']);

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame('SET a ?; GET a', $span->getAttributes()->get('db.query.text'));
    }

    public function test_exec_with_nothing_queued_is_a_command(): void
    {
        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('EXEC', $span->getName());
        $this->assertFalse($span->getAttributes()->has('db.operation.batch.size'));
    }

    public function test_discard_drops_what_was_queued(): void
    {
        $this->redis->mode = 1;
        $this->call('set', ['a', '1']);
        $this->redis->mode = 0;
        $this->call('discard');
        $this->call('exec');

        $this->assertSame('DISCARD', $this->span(0)->getName());
        $this->assertSame('EXEC', $this->span(1)->getName());
    }

    public function test_an_error_the_command_produced_is_reported(): void
    {
        $method = FakeRedis::class . '::get';
        $this->hooks->pre($method, $this->redis, ['key']);
        $this->redis->lastError = 'WRONGTYPE Operation against a key holding the wrong kind of value';
        $this->hooks->post($method, $this->redis, ['key'], false);

        $span = $this->span(0);
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('WRONGTYPE', $span->getAttributes()->get('db.response.status_code'));
    }

    public function test_an_error_from_before_the_command_is_not_reported(): void
    {
        $this->redis->lastError = 'ERR an earlier error';

        $this->call('get', ['key']);

        $this->assertSame(StatusCode::STATUS_UNSET, $this->span(0)->getStatus()->getCode());
    }

    public function test_a_client_that_is_not_connected_is_reported_without_an_endpoint(): void
    {
        $this->redis->connected = false;

        $this->call('get', ['key']);

        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('server.address'));
    }

    public function test_the_end_of_a_command_that_was_not_started_is_ignored(): void
    {
        $this->hooks->post(FakeRedis::class . '::get', $this->redis, ['key']);

        $this->assertCount(0, $this->spanStorage);
    }

    private function call(string $method, array $params = []): void
    {
        $this->hooks->pre(FakeRedis::class . '::' . $method, $this->redis, $params);
        $this->hooks->post(FakeRedis::class . '::' . $method, $this->redis, $params);
    }

    private function span(int $index): ImmutableSpan
    {
        $span = $this->spanStorage[$index] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
