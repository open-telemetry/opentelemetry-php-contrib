<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Integration;

use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Response\ServerException;

final class PredisTest extends TestCase
{
    use TestState;

    private Client $client;

    protected function setUp(): void
    {
        $this->client = new Client(['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3]);
        $this->client->connect();
        $this->client->flushdb();
        $this->spanStorage->exchangeArray([]);
    }

    public function test_a_command(): void
    {
        $this->client->set('greeting', 'hello');

        $span = $this->span(0);
        $this->assertCount(1, $this->spanStorage);
        $this->assertSame('SET', $span->getName());
        $this->assertSame('redis', $span->getAttributes()->get('db.system.name'));
        $this->assertSame('SET', $span->getAttributes()->get('db.operation.name'));
        $this->assertSame('SET greeting ?', $span->getAttributes()->get('db.query.text'));
        $this->assertSame('3', $span->getAttributes()->get('db.namespace'));
        $this->assertSame(getenv('REDIS_HOST') ?: 'localhost', $span->getAttributes()->get('server.address'));
        $this->assertFalse($span->getAttributes()->has('server.port'));
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function test_a_pipeline_is_one_batch(): void
    {
        $this->client->pipeline(static function ($pipeline): void {
            $pipeline->set('a', '1');
            $pipeline->set('b', '2');
            $pipeline->get('a');
        });

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('PIPELINE', $span->getName());
        $this->assertSame(3, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; SET b ?; GET a', $span->getAttributes()->get('db.query.text'));
    }

    public function test_an_error_reply_thrown_as_an_exception(): void
    {
        $this->client->set('text', 'not a number');
        $this->spanStorage->exchangeArray([]);

        try {
            $this->client->incr('text');
            $this->fail('Redis accepted INCR on a string.');
        } catch (ServerException) {
        }

        $span = $this->span(0);
        $this->assertSame('INCR', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
        $this->assertSame(ServerException::class, $span->getAttributes()->get('error.type'));
    }

    public function test_an_error_reply_returned(): void
    {
        $client = new Client(
            ['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3],
            ['exceptions' => false],
        );
        $client->lpush('list', ['item']);
        $this->spanStorage->exchangeArray([]);

        $client->get('list');

        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('WRONGTYPE', $span->getAttributes()->get('db.response.status_code'));
        $this->assertSame('WRONGTYPE', $span->getAttributes()->get('error.type'));
    }

    public function test_an_error_reply_returned_from_a_pipeline(): void
    {
        $client = new Client(
            ['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3],
            ['exceptions' => false],
        );
        $client->set('text', 'not a number');
        $this->spanStorage->exchangeArray([]);

        $client->pipeline(function ($pipeline): void {
            $pipeline->set('a', '1');
            $pipeline->incr('text');
        });

        $span = $this->span(0);
        $this->assertCount(1, $this->spanStorage);
        $this->assertSame('PIPELINE', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
        $this->assertSame('ERR', $span->getAttributes()->get('error.type'));
    }

    private function span(int $index): ImmutableSpan
    {
        $span = $this->spanStorage[$index] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
