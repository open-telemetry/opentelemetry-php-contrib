<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\Configuration;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\FakeRedis;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\FakeRedisInstrumentation;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\FakeRedisOfAnApplication;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\FakeRedisOfAnApplicationExtended;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
            FakeRedis::class . '::multi',
            FakeRedis::class . '::pipeline',
            FakeRedis::class . '::rawCommand',
            FakeRedis::class . '::reset',
            FakeRedis::class . '::sContains',
            FakeRedis::class . '::sendEcho',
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

    public function test_an_alias_of_phpredis_5_is_reported_as_its_command(): void
    {
        $this->call('sContains', ['set', 'member']);
        $this->call('sendEcho', ['a secret']);

        $this->assertSame('SISMEMBER', $this->span(0)->getName());
        $this->assertSame('ECHO', $this->span(1)->getName());
        $this->assertSame('ECHO ?', $this->span(1)->getAttributes()->get('db.query.text'));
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

    public function test_a_command_the_client_does_not_queue_is_left_out_of_the_batch(): void
    {
        $this->redis->mode = 2;
        $rejected = FakeRedis::class . '::rawCommand';
        $this->hooks->pre($rejected, $this->redis, ['SET', 'key', []]);
        $this->hooks->post($rejected, $this->redis, ['SET', 'key', []], false);
        $thrown = FakeRedis::class . '::set';
        $this->hooks->pre($thrown, $this->redis, ['key']);
        $this->hooks->post($thrown, $this->redis, ['key'], null, new RuntimeException('Wrong parameter count'));
        $this->call('get', ['key'], $this->redis);

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        $this->assertSame('GET key', $span->getAttributes()->get('db.query.text'));
        $this->assertFalse($span->getAttributes()->has('db.operation.batch.size'));
    }

    public function test_a_large_batch_shows_its_first_commands(): void
    {
        $this->redis->mode = 2;
        for ($i = 0; $i < 1000; $i++) {
            $this->call('set', ['key:' . $i, 'value'], $this->redis);
        }

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame(1000, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame(16, substr_count((string) $span->getAttributes()->get('db.query.text'), 'SET key:'));
    }

    public function test_reset_is_sent_at_once_and_drops_what_was_queued(): void
    {
        $this->redis->mode = 1;
        $this->call('set', ['old', '1'], $this->redis);
        $this->call('reset', [], true);
        $this->call('set', ['new', '2'], $this->redis);

        $this->call('exec');

        $this->assertSame('RESET', $this->span(0)->getName());
        $span = $this->span(1);
        $this->assertSame('SET', $span->getName());
        $this->assertSame('SET new ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_reset_that_fails_keeps_what_was_queued(): void
    {
        $this->redis->mode = 1;
        $this->call('set', ['old', '1'], $this->redis);
        $this->call('reset', [], false);
        $this->call('set', ['new', '2'], $this->redis);

        $this->call('exec');

        $this->assertSame('RESET', $this->span(0)->getName());
        $this->assertSame('SET old ?; SET new ?', $this->span(1)->getAttributes()->get('db.query.text'));
    }

    public function test_a_batch_that_was_never_sent_is_dropped_when_the_next_one_starts(): void
    {
        $this->redis->mode = 1;
        $this->call('set', ['old', '1'], $this->redis);
        // Closing the connection, or losing it, puts the client back in this mode.
        $this->redis->mode = 0;
        $this->call('pipeline', [], $this->redis);
        $this->redis->mode = 2;
        $this->call('get', ['new'], $this->redis);

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        $this->assertSame('GET new', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_batch_that_was_never_sent_is_dropped_by_a_command_sent_at_once(): void
    {
        $this->redis->mode = 1;
        $this->call('set', ['old', '1'], $this->redis);
        $this->redis->mode = 0;
        $this->call('get', ['key']);
        $this->redis->mode = 1;
        $this->call('set', ['new', '2'], $this->redis);

        $this->call('exec');

        $this->assertSame('GET', $this->span(0)->getName());
        $this->assertSame('SET new ?', $this->span(1)->getAttributes()->get('db.query.text'));
    }

    public function test_a_client_that_is_queueing_keeps_what_it_queued_when_asked_to_queue_again(): void
    {
        // phpredis returns the client from multi() in a transaction, and Redis still has its commands.
        $this->redis->mode = 1;
        $this->call('set', ['a', '1'], $this->redis);
        $this->call('multi', [], $this->redis);
        $this->call('set', ['b', '2'], $this->redis);

        $this->call('exec');

        $this->assertSame('SET a ?; SET b ?', $this->span(0)->getAttributes()->get('db.query.text'));
    }

    public function test_a_subclass_that_calls_the_method_it_overrides_queues_its_command_once(): void
    {
        $set = FakeRedis::class . '::set';
        $this->redis->mode = 2;
        $this->hooks->pre($set, $this->redis, ['a', '1'], FakeRedisOfAnApplication::class);
        $this->hooks->pre($set, $this->redis, ['a', '1', null]);
        $this->hooks->post($set, $this->redis, ['a', '1', null], $this->redis);
        $this->hooks->post($set, $this->redis, ['a', '1'], $this->redis);

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('SET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('db.operation.batch.size'));
    }

    public function test_a_method_overridden_twice_queues_its_command_once(): void
    {
        $set = FakeRedis::class . '::set';
        $this->redis->mode = 2;
        $this->hooks->pre($set, $this->redis, ['a', '1'], FakeRedisOfAnApplicationExtended::class);
        $this->hooks->pre($set, $this->redis, ['a', '1'], FakeRedisOfAnApplication::class);
        $this->hooks->pre($set, $this->redis, ['a', '1']);
        $this->hooks->post($set, $this->redis, ['a', '1'], $this->redis);
        $this->hooks->post($set, $this->redis, ['a', '1'], $this->redis);
        $this->hooks->post($set, $this->redis, ['a', '1'], $this->redis);

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('SET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('db.operation.batch.size'));
    }

    public function test_a_subclass_that_calls_the_method_it_overrides_twice_queues_both_commands(): void
    {
        $set = FakeRedis::class . '::set';
        $this->redis->mode = 2;
        $this->hooks->pre($set, $this->redis, ['a', '1'], FakeRedisOfAnApplication::class);
        $this->call('set', ['a', '1'], $this->redis);
        $this->call('set', ['a:copy', '1'], $this->redis);
        $this->hooks->post($set, $this->redis, ['a', '1'], $this->redis);

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; SET a:copy ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_subclass_that_does_not_call_the_method_it_overrides_queues_nothing(): void
    {
        $set = FakeRedis::class . '::set';
        $this->redis->mode = 2;
        $this->hooks->pre($set, $this->redis, ['a', '1'], FakeRedisOfAnApplication::class);
        $this->hooks->post($set, $this->redis, ['a', '1'], $this->redis);
        $this->call('get', ['a'], $this->redis);

        $this->call('exec');

        $this->assertSame('GET a', $this->span(0)->getAttributes()->get('db.query.text'));
    }

    public function test_a_command_queued_from_within_another_is_queued_as_well(): void
    {
        // With a PHP serializer, set() serializes its value, and the value can use the client.
        $set = FakeRedis::class . '::set';
        $this->redis->mode = 2;
        $this->hooks->pre($set, $this->redis, ['outer', 'value']);
        $this->hooks->pre($set, $this->redis, ['inner', 'value']);
        $this->hooks->post($set, $this->redis, ['inner', 'value'], $this->redis);
        $this->hooks->post($set, $this->redis, ['outer', 'value'], $this->redis);

        $this->call('exec');

        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame('SET inner ?; SET outer ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_command_sent_from_within_another_ends_its_own_span(): void
    {
        // With a PHP serializer, set() serializes its value, and the value can use the client.
        $set = FakeRedis::class . '::set';
        $get = FakeRedis::class . '::get';
        $this->hooks->pre($set, $this->redis, ['outer', 'value']);
        $this->hooks->pre($get, $this->redis, ['inner']);
        $this->hooks->post($get, $this->redis, ['inner'], 'value');
        $this->assertCount(0, $this->spanStorage);

        $this->redis->lastError = 'ERR the outer command failed';
        $this->hooks->post($set, $this->redis, ['outer', 'value'], false);

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('SET', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
    }

    public function test_a_client_that_connects_to_send_the_command_is_reported_with_its_endpoint(): void
    {
        $this->redis->lazy = true;
        $method = FakeRedis::class . '::get';

        $this->hooks->pre($method, $this->redis, ['key']);
        $this->redis->sent = true;
        $this->hooks->post($method, $this->redis, ['key'], 'value');

        $span = $this->span(0);
        $this->assertSame('lazy.example.com', $span->getAttributes()->get('server.address'));
        $this->assertSame(6380, $span->getAttributes()->get('server.port'));
        $this->assertSame('1', $span->getAttributes()->get('db.namespace'));
    }

    public function test_nothing_is_read_from_the_client_for_a_span_that_is_not_recorded(): void
    {
        $hooks = new RecordingHookManager();
        $notSampled = new Context(new TracerProvider(sampler: new AlwaysOffSampler()));
        (new FakeRedisInstrumentation())->register($hooks, new Configuration(), $notSampled);
        $method = FakeRedis::class . '::get';

        $hooks->pre($method, $this->redis, ['key']);
        $this->redis->lastError = 'ERR an error';
        $hooks->post($method, $this->redis, ['key'], false);

        $this->assertSame(0, $this->redis->lastErrorReads);
        $this->assertCount(0, $this->spanStorage);
    }

    public function test_the_last_error_is_read_for_a_span_that_is_recorded(): void
    {
        $this->call('get', ['key']);

        $this->assertSame(2, $this->redis->lastErrorReads);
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

    private function call(string $method, array $params = [], mixed $result = null): void
    {
        $this->hooks->pre(FakeRedis::class . '::' . $method, $this->redis, $params);
        $this->hooks->post(FakeRedis::class . '::' . $method, $this->redis, $params, $result);
    }

    private function span(int $index): ImmutableSpan
    {
        $span = $this->spanStorage[$index] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
