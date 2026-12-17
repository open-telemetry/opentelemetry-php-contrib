<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Integration;

use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Command\RawCommand;
use Predis\Response\ServerException;
use Predis\Transaction\MultiExec;
use RuntimeException;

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

    public function test_an_atomic_pipeline_is_a_transaction(): void
    {
        $this->client->pipeline(['atomic' => true], static function ($pipeline): void {
            $pipeline->set('a', '1');
            $pipeline->incr('a');
        });

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; INCR a', $span->getAttributes()->get('db.query.text'));
    }

    public function test_the_database_follows_select(): void
    {
        $this->client->select(5);
        $this->client->get('greeting');
        $this->client->pipeline(static function ($pipeline): void {
            $pipeline->get('greeting');
            $pipeline->select(3);
        });
        $this->client->get('greeting');

        // SELECT ran in the database before it.
        $this->assertSame('3', $this->span(0)->getAttributes()->get('db.namespace'));
        $this->assertSame('5', $this->span(1)->getAttributes()->get('db.namespace'));
        $this->assertSame('5', $this->span(2)->getAttributes()->get('db.namespace'));
        $this->assertSame('3', $this->span(3)->getAttributes()->get('db.namespace'));
    }

    public function test_the_database_is_the_first_after_a_reset(): void
    {
        $this->client->select(5);
        // Predis has no method for RESET.
        $this->client->executeCommand(new RawCommand('RESET'));
        $this->client->get('greeting');

        $this->assertSame('RESET', $this->span(1)->getName());
        $this->assertSame('5', $this->span(1)->getAttributes()->get('db.namespace'));
        $this->assertSame('0', $this->span(2)->getAttributes()->get('db.namespace'));
    }

    public function test_a_select_that_fails_does_not_change_the_database(): void
    {
        try {
            $this->client->select(99999);
        } catch (ServerException) {
        }
        $this->client->get('greeting');

        $this->assertSame('3', $this->span(1)->getAttributes()->get('db.namespace'));
    }

    public function test_a_large_pipeline_shows_its_first_commands(): void
    {
        $this->client->pipeline(static function ($pipeline): void {
            for ($i = 0; $i < 200; $i++) {
                $pipeline->set('key:' . $i, 'value');
            }
        });

        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame(200, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame(16, substr_count((string) $span->getAttributes()->get('db.query.text'), 'SET key:'));
    }

    public function test_a_transaction_given_a_callback_is_one_batch(): void
    {
        $responses = $this->client->transaction(static function ($transaction): void {
            $transaction->set('a', '1');
            $transaction->incr('a');
        });

        $this->assertCount(2, (array) $responses);
        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame('MULTI', $span->getAttributes()->get('db.operation.name'));
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; INCR a', $span->getAttributes()->get('db.query.text'));
        $this->assertSame('3', $span->getAttributes()->get('db.namespace'));
        $this->assertSame(getenv('REDIS_HOST') ?: 'localhost', $span->getAttributes()->get('server.address'));
        $this->assertSame(MultiExec::class . '::execute', $span->getAttributes()->get('code.function.name'));
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function test_a_transaction_of_the_same_command_is_named_after_it(): void
    {
        $this->client->transaction(static function ($transaction): void {
            $transaction->set('a', '1');
            $transaction->set('b', '2');
        });

        $this->assertSame('MULTI SET', $this->span($this->lastSpan())->getName());
    }

    public function test_a_transaction_of_one_command_is_reported_as_that_command(): void
    {
        $this->client->transaction(static function ($transaction): void {
            $transaction->set('a', '1');
        });

        $span = $this->span($this->lastSpan());
        $this->assertSame('SET', $span->getName());
        $this->assertFalse($span->getAttributes()->has('db.operation.batch.size'));
    }

    public function test_a_transaction_queued_before_it_is_executed_is_one_batch(): void
    {
        $transaction = $this->client->transaction();
        $this->assertInstanceOf(MultiExec::class, $transaction);
        $transaction->set('a', '1');
        $transaction->incr('a');
        $queued = count($this->spanStorage);
        $transaction->execute();

        $this->assertCount($queued + 1, $this->spanStorage);
        $span = $this->span($this->lastSpan());
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; INCR a', $span->getAttributes()->get('db.query.text'));
    }

    public function test_each_transaction_of_a_client_is_its_own_batch(): void
    {
        $first = $this->client->transaction();
        $this->assertInstanceOf(MultiExec::class, $first);
        $first->set('a', '1');
        $first->set('b', '1');
        $first->exec();
        $second = $this->client->transaction();
        $this->assertInstanceOf(MultiExec::class, $second);
        $second->incr('a');
        $second->get('a');
        $second->get('b');
        $second->exec();

        $batches = array_values(array_filter(
            $this->spanStorage->getArrayCopy(),
            static fn (ImmutableSpan $span): bool => $span->getAttributes()->has('db.operation.batch.size'),
        ));
        $this->assertCount(2, $batches);
        $this->assertSame('SET a ?; SET b ?', $batches[0]->getAttributes()->get('db.query.text'));
        $this->assertSame('INCR a; GET a; GET b', $batches[1]->getAttributes()->get('db.query.text'));
    }

    public function test_a_discarded_transaction_reports_no_batch(): void
    {
        $transaction = $this->client->transaction();
        $this->assertInstanceOf(MultiExec::class, $transaction);
        $transaction->set('old', '1');
        $transaction->discard();
        $transaction->set('new', '2');
        $transaction->get('new');
        $transaction->execute();

        $span = $this->span($this->lastSpan());
        $this->assertSame('SET new ?; GET new', $span->getAttributes()->get('db.query.text'));
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
    }

    public function test_a_transaction_that_fails_is_reported_with_its_error(): void
    {
        $this->client->set('text', 'not a number');
        $this->spanStorage->exchangeArray([]);

        try {
            $this->client->transaction(static function ($transaction): void {
                $transaction->incr('text');
                $transaction->get('text');
            });
            $this->fail('The transaction should have thrown');
        } catch (ServerException) {
        }

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
        $this->assertSame(ServerException::class, $span->getAttributes()->get('error.type'));
    }

    public function test_an_error_reply_returned_from_a_transaction(): void
    {
        $client = new Client(['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3], ['exceptions' => false]);
        $client->set('text', 'not a number');
        $this->spanStorage->exchangeArray([]);

        $client->transaction(['exceptions' => false], static function ($transaction): void {
            $transaction->incr('text');
            $transaction->get('text');
        });

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('error.type'));
    }

    public function test_a_callback_that_throws_ends_the_span_of_its_transaction(): void
    {
        try {
            $this->client->transaction(static function ($transaction): void {
                $transaction->set('a', '1');

                throw new RuntimeException('The application gave up');
            });
            $this->fail('The transaction should have thrown');
        } catch (RuntimeException) {
        }
        $this->client->get('a');

        $this->assertCount(2, $this->spanStorage);
        $this->assertSame(StatusCode::STATUS_ERROR, $this->span(0)->getStatus()->getCode());
        $this->assertSame(RuntimeException::class, $this->span(0)->getAttributes()->get('error.type'));
        $this->assertSame('GET', $this->span(1)->getName());
        $this->assertNotSame($this->span(0)->getSpanId(), $this->span(1)->getParentSpanId());
    }

    public function test_the_database_follows_a_select_in_a_transaction(): void
    {
        $this->client->transaction(static function ($transaction): void {
            $transaction->select(5);
            $transaction->get('greeting');
        });
        $this->client->get('greeting');
        $this->client->select(3);

        $this->assertSame('3', $this->span(0)->getAttributes()->get('db.namespace'));
        $this->assertSame('5', $this->span(1)->getAttributes()->get('db.namespace'));
    }

    public function test_a_select_in_a_pipeline_is_followed_when_another_command_fails(): void
    {
        $client = new Client(
            ['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3],
            ['exceptions' => false],
        );
        $client->select(5);
        $client->set('text', 'not a number');
        $client->select(3);
        $this->spanStorage->exchangeArray([]);

        $client->pipeline(static function ($pipeline): void {
            $pipeline->select(5);
            $pipeline->incr('text');
        });
        $client->get('text');
        $client->del('text');

        $this->assertSame(StatusCode::STATUS_ERROR, $this->span(0)->getStatus()->getCode());
        $this->assertSame('5', $this->span(1)->getAttributes()->get('db.namespace'));
    }

    public function test_a_select_that_fails_in_a_pipeline_is_not_followed(): void
    {
        $client = new Client(
            ['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3],
            ['exceptions' => false],
        );
        $this->spanStorage->exchangeArray([]);

        $client->pipeline(static function ($pipeline): void {
            $pipeline->select(5);
            $pipeline->select(99999);
        });
        $client->get('greeting');

        $this->assertSame('5', $this->span(1)->getAttributes()->get('db.namespace'));
    }

    public function test_a_pipeline_that_throws_leaves_the_database_of_the_connection(): void
    {
        $this->client->select(7);
        $this->client->set('text', 'not a number');
        $this->client->select(5);
        $this->spanStorage->exchangeArray([]);

        try {
            $this->client->pipeline(static function ($pipeline): void {
                $pipeline->select(7);
                $pipeline->incr('text');
            });
            $this->fail('The pipeline should have thrown');
        } catch (ServerException) {
        }
        // Predis closed the connection to throw, and connects again to the database it was given.
        $database = $this->client->executeRaw(['CLIENT', 'INFO']);
        $this->client->get('greeting');
        $this->client->select(7);
        $this->client->del('text');

        $this->assertStringContainsString(' db=3 ', (string) $database);
        $this->assertSame('3', $this->span($this->lastSpan() - 2)->getAttributes()->get('db.namespace'));
    }

    public function test_a_select_in_a_transaction_is_followed_when_another_command_fails(): void
    {
        $this->client->select(5);
        $this->client->set('text', 'not a number');
        $this->client->select(3);
        $this->spanStorage->exchangeArray([]);

        try {
            $this->client->transaction(static function ($transaction): void {
                $transaction->select(5);
                $transaction->incr('text');
            });
            $this->fail('The transaction should have thrown');
        } catch (ServerException) {
        }
        $this->client->get('text');
        $this->client->del('text');

        $this->assertSame('5', $this->span(1)->getAttributes()->get('db.namespace'));
    }

    public function test_a_command_of_another_client_in_the_callback_of_a_transaction_is_reported(): void
    {
        $other = new Client(['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3]);
        $other->connect();

        $this->client->transaction(static function ($transaction) use ($other): void {
            $transaction->set('a', '1');
            $other->incr('counter');
            $transaction->get('a');
        });

        $this->assertCount(2, $this->spanStorage);
        $command = $this->span(0);
        $transaction = $this->span(1);
        $this->assertSame('INCR', $command->getName());
        $this->assertSame('Predis\\Client::executeCommand', $command->getAttributes()->get('code.function.name'));
        $this->assertSame($transaction->getSpanId(), $command->getParentSpanId());
        $this->assertSame('MULTI', $transaction->getName());
        $this->assertSame('SET a ?; GET a', $transaction->getAttributes()->get('db.query.text'));
    }

    public function test_a_command_of_another_client_in_the_callback_of_a_pipeline_is_reported(): void
    {
        $other = new Client(['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3]);
        $other->connect();

        $this->client->pipeline(static function ($pipeline) use ($other): void {
            $pipeline->set('a', '1');
            $other->incr('counter');
            $pipeline->get('a');
        });

        $names = [];
        foreach ($this->spanStorage as $span) {
            $this->assertInstanceOf(ImmutableSpan::class, $span);
            $names[] = $span->getName();
        }
        $this->assertSame(['INCR', 'PIPELINE'], $names);
    }

    public function test_a_transaction_that_is_retried_reports_the_commands_of_the_attempt_that_ran(): void
    {
        $other = new Client(['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3]);
        $this->client->set('counter', '1');
        $attempts = 0;

        $this->client->transaction(
            ['cas' => true, 'watch' => 'counter', 'retry' => 3],
            static function ($transaction) use ($other, &$attempts): void {
                $value = (int) $transaction->get('counter');
                // Redis aborts the first attempt, as the key it watches changes before EXEC.
                if ($attempts++ === 0) {
                    $other->incr('counter');
                }
                $transaction->multi();
                $transaction->set('counter', (string) ($value + 1));
            },
        );

        $this->assertSame(2, $attempts);
        $this->assertSame('3', $this->client->get('counter'));

        $transactions = [];
        foreach ($this->spanStorage as $span) {
            if ($span->getAttributes()->get('code.function.name') === MultiExec::class . '::execute') {
                $transactions[] = $span;
            }
        }
        $this->assertCount(1, $transactions);
        $this->assertSame('SET', $transactions[0]->getName());
        $this->assertFalse($transactions[0]->getAttributes()->has('db.operation.batch.size'));
        $this->assertSame('SET counter ?', $transactions[0]->getAttributes()->get('db.query.text'));
    }

    /**
     * The index of the last span. Predis 2 sends MULTI through the client when the first command
     * is queued, which is a span of its own when that is before the transaction is executed.
     */
    private function lastSpan(): int
    {
        return count($this->spanStorage) - 1;
    }

    private function span(int $index): ImmutableSpan
    {
        $span = $this->spanStorage[$index] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
