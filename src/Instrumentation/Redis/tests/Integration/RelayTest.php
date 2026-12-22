<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Integration;

use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Connection\RelayConnection;
use Relay\Relay;

#[RequiresPhpExtension('relay')]
final class RelayTest extends TestCase
{
    use TestState;

    private Relay $relay;

    protected function setUp(): void
    {
        $this->relay = new Relay();
        $this->relay->connect(getenv('REDIS_HOST') ?: 'localhost', 6379);
        $this->relay->select(3);
        $this->relay->flushdb();
        $this->spanStorage->exchangeArray([]);
    }

    public function test_a_command(): void
    {
        $this->relay->set('greeting', 'hello');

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

    public function test_a_read_answered_from_memory_is_reported(): void
    {
        $this->relay->set('greeting', 'hello');
        $this->relay->get('greeting');
        $this->spanStorage->exchangeArray([]);

        // Relay may answer this from its cache. It is a command to the application either way.
        $this->assertSame('hello', $this->relay->get('greeting'));

        $this->assertCount(1, $this->spanStorage);
        $this->assertSame('GET', $this->span(0)->getName());
    }

    public function test_methods_of_relay_that_are_not_commands_are_not_reported(): void
    {
        $this->relay->idleTime();
        $this->relay->getBytes();
        $this->relay->isTracked('greeting');
        $this->relay->dispatchEvents();
        $this->relay->endpointId();

        $this->assertCount(0, $this->spanStorage);
    }

    public function test_a_module_command_is_named_after_the_module(): void
    {
        // The server has no search module, so the command fails. Its name is what is under test.
        try {
            $this->relay->ftInfo('index');
        } catch (\Throwable) {
        }

        $span = $this->span(0);
        $this->assertSame('FT.INFO', $span->getName());
        $this->assertSame('FT.INFO index', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_pipeline_is_one_batch(): void
    {
        $this->relay->pipeline();
        $this->relay->set('a', '1');
        $this->relay->set('b', '2');
        $this->relay->exec();

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('PIPELINE SET', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
        $this->assertSame('SET a ?; SET b ?', $span->getAttributes()->get('db.query.text'));
    }

    public function test_a_transaction_is_one_batch(): void
    {
        $this->relay->multi();
        $this->relay->set('a', '1');
        $this->relay->incr('a');
        $this->relay->exec();

        $this->assertCount(1, $this->spanStorage);
        $span = $this->span(0);
        $this->assertSame('MULTI', $span->getName());
        $this->assertSame(2, $span->getAttributes()->get('db.operation.batch.size'));
    }

    public function test_an_error_reply(): void
    {
        $this->relay->set('text', 'not a number');
        $this->spanStorage->exchangeArray([]);

        try {
            $this->relay->incr('text');
        } catch (\Throwable) {
        }

        $span = $this->span(0);
        $this->assertSame('INCR', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('ERR', $span->getAttributes()->get('db.response.status_code'));
    }

    /**
     * Predis sends its commands through Relay here, so both clients' hooks see each one.
     */
    public function test_predis_over_relay_reports_a_command_once(): void
    {
        $client = new Client(
            ['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3],
            ['connections' => 'relay'],
        );
        $client->connect();
        $this->assertInstanceOf(RelayConnection::class, $client->getConnection());
        $this->spanStorage->exchangeArray([]);

        $client->set('greeting', 'hello');
        $this->assertSame('hello', $client->get('greeting'));

        $names = [];
        foreach ($this->spanStorage as $span) {
            $this->assertInstanceOf(ImmutableSpan::class, $span);
            $names[] = $span->getName();
        }
        $this->assertSame(['SET', 'GET'], $names);
        // The span is the one Predis reports: it knows the database from its parameters.
        $this->assertSame('Predis\Client::executeCommand', $this->span(0)->getAttributes()->get('code.function.name'));
    }

    /**
     * The transaction is reported once, by Predis. The command the application sends through a
     * Relay client of its own, while the callback runs, is not part of it.
     */
    public function test_another_client_in_the_callback_of_a_predis_transaction_over_relay_is_reported(): void
    {
        $client = new Client(
            ['host' => getenv('REDIS_HOST') ?: 'localhost', 'port' => 6379, 'database' => 3],
            ['connections' => 'relay'],
        );
        $client->connect();
        $this->spanStorage->exchangeArray([]);

        $client->transaction(function ($transaction): void {
            $transaction->set('a', '1');
            $this->relay->incr('counter');
            $transaction->get('a');
        });

        $spans = [];
        foreach ($this->spanStorage as $span) {
            $this->assertInstanceOf(ImmutableSpan::class, $span);
            $spans[] = $span->getName() . ' by ' . $span->getAttributes()->get('code.function.name');
        }
        $this->assertSame(['INCR by Relay\\Relay::incr', 'MULTI by Predis\\Transaction\\MultiExec::execute'], $spans);
    }

    public function test_keys_and_values_given_as_an_array(): void
    {
        $this->relay->mset(['a' => 'secret', 'b' => 'secret']);

        $this->assertSame('MSET a ? ? ?', $this->span(0)->getAttributes()->get('db.query.text'));
    }

    public function test_a_client_that_connects_when_it_is_used_is_reported_with_its_endpoint(): void
    {
        $relay = new Relay(host: getenv('REDIS_HOST') ?: 'localhost', port: 6379);
        if ($relay->isConnected()) {
            $this->markTestSkipped('This version of Relay connects on construction');
        }
        $this->spanStorage->exchangeArray([]);

        $relay->get('greeting');

        $span = $this->span(0);
        $this->assertSame('GET', $span->getName());
        $this->assertSame(getenv('REDIS_HOST') ?: 'localhost', $span->getAttributes()->get('server.address'));
    }

    private function span(int $index): ImmutableSpan
    {
        $span = $this->spanStorage[$index] ?? null;
        $this->assertInstanceOf(ImmutableSpan::class, $span);

        return $span;
    }
}
