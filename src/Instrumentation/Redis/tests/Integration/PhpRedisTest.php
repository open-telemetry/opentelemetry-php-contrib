<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Integration;

use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Redis;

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

    private function span(int $index): ImmutableSpan
    {
        $span = $this->spanStorage[$index] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
