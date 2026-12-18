<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Integration;

use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RedisThatOverridesSet;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\UsesRedisWhenSerialized;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionClass;

#[RequiresPhpExtension('redis')]
final class PhpRedisTest extends TestCase
{
    use TestState;

    private Redis $redis;

    protected function setUp(): void
    {
        $this->redis = new Redis();
        $this->redis->connect(getenv('REDIS_HOST') ?: 'localhost', 6379);
        $this->redis->select(3);
        $this->redis->flushDB();
        $this->spanStorage->exchangeArray([]);
    }

    public function test_a_command(): void
    {
        $this->redis->set('greeting', 'hello');

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('SET', $span->getName());
        $this->assertSame('redis', $span->getAttributes()->get('db.system.name'));
        $this->assertSame('SET', $span->getAttributes()->get('db.operation.name'));
        $this->assertSame('SET greeting ?', $span->getAttributes()->get('db.query.text'));
        $this->assertSame('3', $span->getAttributes()->get('db.namespace'));
        $this->assertSame(getenv('REDIS_HOST') ?: 'localhost', $span->getAttributes()->get('server.address'));
        $this->assertFalse($span->getAttributes()->has('server.port'));
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function test_a_method_named_differently_from_its_command(): void
    {
        $this->redis->sAddArray('colours', ['red', 'green']);

        $this->assertSame('SADD', $this->span(0)->getName());
    }

    public function test_a_raw_command(): void
    {
        $this->redis->rawCommand('set', 'greeting', 'hello');

        $span = $this->span(0);
        $this->assertSame('SET', $span->getName());
        $this->assertSame('SET greeting ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_pipeline_is_one_batch(): void
    {
        $this->redis->pipeline();
        $this->redis->set('a', '1');
        $this->redis->set('b', '2');
        $this->redis->exec();

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; SET b ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_transaction_is_one_batch(): void
    {
        $this->redis->multi();
        $this->redis->set('a', '1');
        $this->redis->incr('a');
        $this->redis->exec();

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
    }

    public function test_a_discarded_transaction_reports_no_batch(): void
    {
        $this->redis->multi();
        $this->redis->set('a', '1');
        $this->redis->discard();
        $this->redis->get('a');

        $this->assertCount(2, $this->spanStorage);
        $this->assertSame('DISCARD', $this->span(0)->getName());
        $this->assertSame('GET', $this->span(1)->getName());
    }

    public function test_an_error_reply(): void
    {
        $this->redis->set('text', 'not a number');
        $this->spanStorage->exchangeArray([]);

        $this->assertFalse($this->redis->incr('text'));

        $span = $this->span(0);
        $this->assertSame('INCR', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
        $this->assertSame('ERR', $span->getAttributes()->get('error.type'));
    }

    public function test_an_old_error_is_not_reported_again(): void
    {
        $this->redis->set('text', 'not a number');
        $this->redis->incr('text');
        $this->spanStorage->exchangeArray([]);

        // The error of the INCR is still the last error, and this GET of a missing key returns false too.
        $this->assertFalse($this->redis->get('missing'));

        $this->assertSame(StatusCode::STATUS_UNSET, $this->span(0)->getStatus()->getCode());
    }

    public function test_keys_and_values_given_as_an_array(): void
    {
        $this->redis->mSet(['a' => 'secret', 'b' => 'secret']);
        $this->redis->hMSet('hash', ['field' => 'secret', 'other' => 'secret']);
        $this->redis->del(['a', 'b']);

        $this->assertSame('MSET a ? ? ?', $this->span(0)->getAttributes()->get('db.query.text'));
        $this->assertSame('HMSET hash ? ? ? ?', $this->span(1)->getAttributes()->get('db.query.text'));
        $this->assertSame('DEL a ?', $this->span(2)->getAttributes()->get('db.query.text'));
    }

    public function test_a_command_the_extension_does_not_queue_is_left_out_of_the_batch(): void
    {
        $this->redis->pipeline();
        $this->assertFalse(@$this->redis->rawCommand('SET', 'key', []));
        $this->redis->get('key');
        $this->redis->exec();

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('db.operation.batch.size'));
    }

    public function test_reset_drops_what_was_queued(): void
    {
        if (!(new ReflectionClass(Redis::class))->hasMethod('reset')) {
            $this->markTestSkipped('This version of phpredis has no reset()');
        }

        $this->redis->multi();
        $this->redis->set('old', '1');
        $this->redis->reset();
        $this->redis->multi();
        $this->redis->set('new', '2');
        $this->redis->exec();

        $this->assertCount(2, $this->spanStorage);
        $this->assertSame('RESET', $this->span(0)->getName());
        $span = $this->span(1);
        $this->assertSame('SET', $span->getName());
        $this->assertSame('SET new ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_commands_queued_before_the_connection_was_closed_are_not_in_a_later_batch(): void
    {
        $host = getenv('REDIS_HOST') ?: 'localhost';

        $this->redis->multi();
        $this->redis->set('a', '1');
        $this->redis->close();
        $this->redis->connect($host, 6379);
        $this->redis->pipeline();
        $this->redis->get('b');
        $this->redis->exec();

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        $this->assertSame('GET b', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_transaction_that_is_started_twice_keeps_its_commands(): void
    {
        $this->redis->multi();
        $this->redis->set('a', '1');
        $this->redis->multi();
        $this->redis->incr('a');
        $replies = $this->redis->exec();

        // Redis ran both, so both are reported.
        $this->assertSame([true, 2], $replies);
        $span = $this->span(0);
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame('SET a ?; INCR a', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_subclass_queues_the_commands_it_calls_the_method_it_overrides_for(): void
    {
        if (version_compare((string) phpversion('redis'), '6.0.0', '<')) {
            $this->markTestSkipped('The subclass is written for the method signatures of phpredis 6');
        }

        $redis = new RedisThatOverridesSet();
        $redis->connect(getenv('REDIS_HOST') ?: 'localhost', 6379);
        $redis->select(3);
        $this->spanStorage->exchangeArray([]);
        $redis->pipeline();
        $redis->set('a', '1');
        $replies = $redis->exec();

        $this->assertSame([true, true], $replies);
        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a:copy ? ?; SET a ? ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_command_sent_while_a_value_is_serialized_ends_its_own_span(): void
    {
        $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
        $this->redis->set('outer', new UsesRedisWhenSerialized($this->redis));
        $this->redis->get('after');

        // The command within is not reported apart: it is part of the one around it.
        $this->assertCount(2, $this->spanStorage);
        $this->assertSame('SET', $this->span(0)->getName());
        $this->assertSame('GET', $this->span(1)->getName());
        $this->assertGreaterThanOrEqual($this->span(0)->getEndEpochNanos(), $this->span(1)->getStartEpochNanos());
    }

    public function test_reading_the_endpoint_does_not_connect_a_client_that_connects_when_it_is_used(): void
    {
        if (version_compare((string) phpversion('redis'), '6.0.0', '<')) {
            $this->markTestSkipped('This version of phpredis is not given its server on construction');
        }

        $connections = fn (): int => count((array) $this->redis->client('list'));
        $before = $connections();
        $this->spanStorage->exchangeArray([]);

        $redis = new Redis(['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379]);
        $this->assertFalse($redis->isConnected());
        $redis->get('greeting');

        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        // The server is read once the command has connected the client.
        $this->assertSame(getenv('REDIS_HOST') ?: 'localhost', $span->getAttributes()->get('server.address'));
        $this->assertSame('0', $span->getAttributes()->get('db.namespace'));
        $this->spanStorage->exchangeArray([]);
        $this->assertSame($before + 1, $connections());
    }

    private function span(int $index): ImmutableSpan
    {
        $span = $this->spanStorage[$index] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
