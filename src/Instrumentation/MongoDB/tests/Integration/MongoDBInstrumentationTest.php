<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\MongoDB\tests\Integration;

use ArrayObject;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use MongoDB\Operation\FindOne;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\Contrib\Instrumentation\MongoDB\MongoDBTraceAttributes;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use PHPUnit\Framework\TestCase;

final class MongoDBInstrumentationTest extends TestCase
{
    private const DATABASE_NAME = 'db';
    private const COLLECTION_NAME = 'coll';
    private string $host;
    private int $port;
    private string $uri;
    private ScopeInterface $scope;
    /** @var ArrayObject<int,ImmutableSpan> */
    private ArrayObject $storage;
    private ?ImmutableSpan $span = null;

    public function setUp(): void
    {
        $this->host = $_SERVER['MONGODB_HOST'] ?? '127.0.0.1';
        $this->port = (int) ($_SERVER['MONGODB_PORT'] ?? 27017);
        $this->uri = "mongodb://$this->host:$this->port";
        /** @psalm-suppress MixedPropertyTypeCoercion */
        $this->storage = new ArrayObject();
        $tracerProvider = new TracerProvider(
            new SimpleSpanProcessor(
                new InMemoryExporter($this->storage)
            )
        );

        $this->scope = Configurator::create()
            ->withTracerProvider($tracerProvider)
            ->activate();
    }

    public function tearDown(): void
    {
        $this->scope->detach();
    }

    public function test_mongodb_find_one(): void
    {
        $manager = new Manager($this->uri);

        $find = new FindOne(self::DATABASE_NAME, self::COLLECTION_NAME, ['a' => 'b']);

        $find->execute($manager->selectServer());

        $this->assertCount(1, $this->storage);
        $this->span = $this->storage->offsetGet(0);

        /** @psalm-suppress RedundantConditionGivenDocblockType */
        self::assertNotNull($this->span);
        self::assertSame('MongoDB coll.find', $this->span->getName());
        self::assertSame(SpanKind::KIND_CLIENT, $this->span->getKind());
        $attributes = $this->span->getAttributes();
        self::assertSame('mongodb', $attributes->get(DbAttributes::DB_SYSTEM_NAME));
        self::assertSame(self::DATABASE_NAME, $attributes->get(DbAttributes::DB_NAMESPACE));
        self::assertSame('find', $attributes->get(DbAttributes::DB_OPERATION_NAME));
        self::assertSame(self::COLLECTION_NAME, $attributes->get(DbAttributes::DB_COLLECTION_NAME));
        self::assertSame($this->host, $attributes->get(ServerAttributes::SERVER_ADDRESS));
        self::assertSame($this->port, $attributes->get(ServerAttributes::SERVER_PORT));
        self::assertSame('tcp', $attributes->get(NetworkAttributes::NETWORK_TRANSPORT));
        self::assertTrue($attributes->get(MongoDBTraceAttributes::DB_MONGODB_MASTER));
        self::assertFalse($attributes->get(MongoDBTraceAttributes::DB_MONGODB_READ_ONLY));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_CONNECTION_ID));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_REQUEST_ID));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_OPERATION_ID));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_MAX_WIRE_VERSION));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_MIN_WIRE_VERSION));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_MAX_BSON_OBJECT_SIZE_BYTES));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_MAX_MESSAGE_SIZE_BYTES));
        self::assertIsNumeric($attributes->get(MongoDBTraceAttributes::DB_MONGODB_MAX_WRITE_BATCH_SIZE));
    }

    public function test_mongodb_get_more_records_collection_name(): void
    {
        $manager = new Manager($this->uri);
        $namespace = self::DATABASE_NAME . '.' . self::COLLECTION_NAME;

        $bulk = new BulkWrite();
        $bulk->delete([]);
        $bulk->insert(['n' => 1]);
        $bulk->insert(['n' => 2]);
        $manager->executeBulkWrite($namespace, $bulk);

        // A batch size of 1 makes the driver fetch the second document with a getMore command.
        foreach ($manager->executeQuery($namespace, new Query([], ['batchSize' => 1])) as $_) {
        }

        $getMoreSpans = array_values(array_filter(
            iterator_to_array($this->storage),
            static fn (ImmutableSpan $span): bool => $span->getAttributes()->get(DbAttributes::DB_OPERATION_NAME) === 'getMore',
        ));

        self::assertNotEmpty($getMoreSpans);
        foreach ($getMoreSpans as $span) {
            self::assertSame('MongoDB ' . self::COLLECTION_NAME . '.getMore', $span->getName());
            self::assertSame(self::COLLECTION_NAME, $span->getAttributes()->get(DbAttributes::DB_COLLECTION_NAME));
        }
    }

    public function test_mongodb_explain_records_collection_name(): void
    {
        $manager = new Manager($this->uri);

        $manager->executeCommand(self::DATABASE_NAME, new Command([
            'explain' => ['find' => self::COLLECTION_NAME, 'filter' => new \stdClass()],
            'verbosity' => 'queryPlanner',
        ]));

        $explainSpans = array_values(array_filter(
            iterator_to_array($this->storage),
            static fn (ImmutableSpan $span): bool => $span->getAttributes()->get(DbAttributes::DB_OPERATION_NAME) === 'explain',
        ));

        self::assertCount(1, $explainSpans);
        self::assertSame('MongoDB ' . self::COLLECTION_NAME . '.explain', $explainSpans[0]->getName());
        self::assertSame(self::COLLECTION_NAME, $explainSpans[0]->getAttributes()->get(DbAttributes::DB_COLLECTION_NAME));
    }

    public function test_mongodb_write_error_sets_error_status(): void
    {
        $manager = new Manager($this->uri);
        // A collection of its own, dropped afterwards, so the document it leaves cannot affect other tests.
        $collection = 'write_errors';
        $namespace = self::DATABASE_NAME . '.' . $collection;

        try {
            $bulk = new BulkWrite();
            $bulk->insert(['_id' => 1]);
            $manager->executeBulkWrite($namespace, $bulk);

            $bulk = new BulkWrite();
            $bulk->insert(['_id' => 1]);

            try {
                $manager->executeBulkWrite($namespace, $bulk);
                self::fail('The duplicate key should have been rejected');
            } catch (BulkWriteException) {
            }
        } finally {
            $manager->executeCommand(self::DATABASE_NAME, new Command(['drop' => $collection]));
        }

        $insertSpans = array_values(array_filter(
            iterator_to_array($this->storage),
            static fn (ImmutableSpan $span): bool => $span->getAttributes()->get(DbAttributes::DB_OPERATION_NAME) === 'insert',
        ));

        self::assertCount(2, $insertSpans);
        self::assertSame(StatusCode::STATUS_UNSET, $insertSpans[0]->getStatus()->getCode());
        self::assertNull($insertSpans[0]->getAttributes()->get(ErrorAttributes::ERROR_TYPE));

        $rejected = $insertSpans[1];
        self::assertSame(StatusCode::STATUS_ERROR, $rejected->getStatus()->getCode());
        // The server's message names the duplicate key's value, so it is left out.
        self::assertSame('1 write error', $rejected->getStatus()->getDescription());
        self::assertSame('11000', $rejected->getAttributes()->get(DbAttributes::DB_RESPONSE_STATUS_CODE));
        self::assertSame('11000', $rejected->getAttributes()->get(ErrorAttributes::ERROR_TYPE));
    }
}
