<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Integration;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Version;
use OpenTelemetry\TestUtils\TestState;
use OpenTelemetry\TestUtils\TraceStructureAssertionTrait;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

class PDOInstrumentationTest extends TestCase
{
    use TestState;
    use TraceStructureAssertionTrait;

    private const FILL_SUMMARY = 'CREATE TABLE `technology` INSERT technology';

    private function createDB(): PDO
    {
        return new PDO('sqlite::memory:');
    }

    private function createDBWithNewSubclass(): PDO
    {
        if (!class_exists('Pdo\Sqlite')) {
            $this->markTestSkipped('Pdo\Sqlite class is not available in this PHP version');
        }

        /** @psalm-suppress UndefinedMethod */
        return PDO::connect('sqlite::memory:');
    }

    private function fillDB():string
    {
        return <<<SQL
        CREATE TABLE `technology` (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(25) NOT NULL,
            date DATE NOT NULL
        );

        INSERT INTO technology(`name`, `date`)
        VALUES
            ('PHP', '1993-04-05'),
            ('CPP', '1979-05-06');

        SQL;
    }

    public function test_pdo_construct(): void
    {
        $this->assertCount(0, $this->spanStorage);
        self::createDB();
        $this->assertCount(1, $this->spanStorage);
        $span = $this->spanStorage->offsetGet(0);
        $this->assertSame('PDO::__construct', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
    }

    /**
     * @psalm-suppress UndefinedClass
     * @psalm-suppress InvalidClass
     */
    public function test_pdo_sqlite_subclass(): void
    {
        // skip if php version is less than 8.4
        if (version_compare(PHP_VERSION, '8.4', '<')) {
            $this->markTestSkipped('Pdo\Sqlite class is not available in this PHP version');
        }

        $this->assertCount(0, $this->spanStorage);

        /**
         * Fully qualified so the `use PDO;` import above does not resolve
         * `Pdo\Sqlite` to `PDO\Sqlite` (class aliases are case-insensitive).
         *
         * @psalm-suppress UndefinedClass
         * @psalm-suppress InvalidClass
         * @var \Pdo\Sqlite $db
         */
        $db = self::createDBWithNewSubclass();
        $this->assertCount(1, $this->spanStorage);
        $span = $this->spanStorage->offsetGet(0);
        $this->assertSame('PDO::connect', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));

        // Test that the subclass-specific methods work
        $db->createFunction('test_function', static fn ($value) => strtoupper($value));

        // Test that standard PDO operations still work
        $db->exec($this->fillDB());
        $span = $this->spanStorage->offsetGet(1);
        $this->assertSame(self::FILL_SUMMARY, $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(2, $this->spanStorage);

        // Test that the custom function works
        $result = $db->query("SELECT test_function('hello')")->fetchColumn();
        $this->assertEquals('HELLO', $result);
        $span = $this->spanStorage->offsetGet(2);
        $this->assertSame('SELECT', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(3, $this->spanStorage);
    }

    public function test_constructor_exception(): void
    {
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('could not find driver');
        new PDO('unknown:foo');
    }

    public function test_statement_execution(): void
    {
        $db =  self::createDB();
        $statement = self::fillDB();

        $db->exec($statement);
        $span = $this->spanStorage->offsetGet(1);
        $this->assertSame(self::FILL_SUMMARY, $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertFalse($db->inTransaction());
        $this->assertCount(2, $this->spanStorage);

        $sth = $db->prepare('SELECT * FROM `technology`');
        $span = $this->spanStorage->offsetGet(2);
        $this->assertSame('PDO::prepare', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(3, $this->spanStorage);

        $sth->execute();
        $span = $this->spanStorage->offsetGet(3);
        $this->assertSame('SELECT `technology`', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(4, $this->spanStorage);

        $sth->fetchAll();
        $span = $this->spanStorage->offsetGet(4);
        $this->assertSame('PDOStatement::fetchAll', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(5, $this->spanStorage);

        $db->query('SELECT * FROM `technology`');
        $span = $this->spanStorage->offsetGet(5);
        $this->assertSame('SELECT `technology`', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(6, $this->spanStorage);
    }

    public function test_transaction(): void
    {
        $db =  self::createDB();
        $result = $db->beginTransaction();
        $span = $this->spanStorage->offsetGet(1);
        $this->assertSame('BEGIN memory', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(2, $this->spanStorage);
        $this->assertSame($result, true);

        $statement = self::fillDB();
        $db->exec($statement);
        $result = $db->commit();
        $span = $this->spanStorage->offsetGet(3);
        $this->assertSame('COMMIT memory', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(4, $this->spanStorage);
        $this->assertTrue($result);

        $result = $db->beginTransaction();
        $this->assertTrue($result);
        $this->assertTrue($db->inTransaction());

        $db->exec("INSERT INTO technology(`name`, `date`) VALUES('Java', '1995-05-23');");
        $result = $db->rollback();
        $span = $this->spanStorage->offsetGet(6);
        $this->assertSame('ROLLBACK memory', $span->getName());
        $this->assertEquals('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(7, $this->spanStorage);
        $this->assertTrue($result);
        $this->assertFalse($db->inTransaction());

        $sth = $db->prepare('SELECT * FROM `technology`');
        $sth->execute();
        $this->assertSame(2, count($sth->fetchAll()));
    }

    public function test_execute_and_fetch_all_spans_linked_to_prepared_statement_span(): void
    {
        //setup
        $db = self::createDB();
        $this->assertCount(1, $this->spanStorage, 'pdo constructor span');
        $db->exec($this->fillDB());
        $this->assertCount(2, $this->spanStorage, 'pdo exec span');

        //prepare query
        $stmt = $db->prepare('select * from `technology`');
        $this->assertCount(3, $this->spanStorage, 'statement prepare span');
        $prepareSpan = $this->spanStorage->offsetGet(2);
        $this->assertSame('PDO::prepare', $prepareSpan->getName());

        //execute prepared query
        $stmt->execute();
        $this->assertCount(4, $this->spanStorage, 'statement execute span');
        $executeSpan = $this->spanStorage->offsetGet(3);
        $this->assertSame('select `technology`', $executeSpan->getName());

        //verify prepared statement linked to execute
        $this->assertCount(1, $executeSpan->getLinks());
        $this->assertEquals($prepareSpan->getContext(), $executeSpan->getLinks()[0]->getSpanContext());

        //fetch prepared query
        $this->assertSame(2, count($stmt->fetchAll()));
        $this->assertCount(5, $this->spanStorage, 'statement fetchAll span');
        $fetchAllSpan = $this->spanStorage->offsetGet(4);
        $this->assertSame('PDOStatement::fetchAll', $fetchAllSpan->getName());

        //verify prepared statement linked to fetchAll
        $this->assertCount(1, $fetchAllSpan->getLinks());
        $this->assertEquals($prepareSpan->getContext(), $fetchAllSpan->getLinks()[0]->getSpanContext());
    }

    /**
     * Tests that the db statement is encoded as UTF-8, this is relevant for grpc exporter which expects UTF-8 encoding.
     */
    public function test_encode_db_statement_as_utf8(): void
    {
        //setup
        $db = self::createDB();
        $db->exec($this->fillDB());

        $non_utf8_id = mb_convert_encoding('rückwärts', 'ISO-8859-1', 'UTF-8');

        $db->prepare("SELECT id FROM technology WHERE id = '{$non_utf8_id}'");
        $span_db_prepare = $this->spanStorage->offsetGet(2);
        $this->assertTrue(mb_check_encoding($span_db_prepare->getAttributes()->get(DbAttributes::DB_QUERY_TEXT), 'UTF-8'));
        $this->assertCount(3, $this->spanStorage);

        $db->query("SELECT id FROM technology WHERE id = '{$non_utf8_id}'");
        $span_db_query = $this->spanStorage->offsetGet(3);
        $this->assertTrue(mb_check_encoding($span_db_query->getAttributes()->get(DbAttributes::DB_QUERY_TEXT), 'UTF-8'));
        $this->assertCount(4, $this->spanStorage);

        $db->exec("SELECT id FROM technology WHERE id = '{$non_utf8_id}'");
        $span_db_exec = $this->spanStorage->offsetGet(4);
        $this->assertTrue(mb_check_encoding($span_db_exec->getAttributes()->get(DbAttributes::DB_QUERY_TEXT), 'UTF-8'));
        $this->assertCount(5, $this->spanStorage);
    }

    public function test_span_hierarchy_with_pdo_operations(): void
    {
        $this->assertCount(0, $this->spanStorage);

        // Create a server span
        $tracer = Globals::tracerProvider()->getTracer('test');
        /** @var SpanInterface $serverSpan */
        $serverSpan = $tracer->spanBuilder('HTTP GET /api/users')
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->startSpan();

        // Create scope for server span
        $serverScope = Context::storage()->attach($serverSpan->storeInContext(Context::getCurrent()));

        // Create an internal span (simulating business logic)
        /** @var SpanInterface $internalSpan */
        $internalSpan = $tracer->spanBuilder('processUserData')
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->startSpan();

        // Create scope for internal span
        $internalScope = Context::storage()->attach($internalSpan->storeInContext(Context::getCurrent()));

        // Perform PDO operations within the internal span context
        $db = self::createDB();
        $this->assertCount(1, $this->spanStorage); // PDO constructor span

        // Create and populate test table
        $db->exec($this->fillDB());
        $this->assertCount(2, $this->spanStorage); // PDO exec span

        // Query data
        $stmt = $db->prepare('SELECT * FROM technology WHERE name = ?');
        $this->assertCount(3, $this->spanStorage); // PDO prepare span

        $stmt->execute(['PHP']);
        $this->assertCount(4, $this->spanStorage); // PDOStatement execute span

        $result = $stmt->fetchAll();
        $this->assertCount(5, $this->spanStorage); // PDOStatement fetchAll span

        // Verify span hierarchy
        /** @var ImmutableSpan $pdoSpan */
        $pdoSpan = $this->spanStorage->offsetGet(0);
        /** @var ImmutableSpan $execSpan */
        $execSpan = $this->spanStorage->offsetGet(1);
        /** @var ImmutableSpan $prepareSpan */
        $prepareSpan = $this->spanStorage->offsetGet(2);
        /** @var ImmutableSpan $executeSpan */
        $executeSpan = $this->spanStorage->offsetGet(3);
        /** @var ImmutableSpan $fetchAllSpan */
        $fetchAllSpan = $this->spanStorage->offsetGet(4);

        // All PDO spans should be children of the internal span
        $this->assertEquals($internalSpan->getContext()->getSpanId(), $pdoSpan->getParentSpanId());
        $this->assertEquals($internalSpan->getContext()->getSpanId(), $execSpan->getParentSpanId());
        $this->assertEquals($internalSpan->getContext()->getSpanId(), $prepareSpan->getParentSpanId());
        $this->assertEquals($internalSpan->getContext()->getSpanId(), $executeSpan->getParentSpanId());
        $this->assertEquals($internalSpan->getContext()->getSpanId(), $fetchAllSpan->getParentSpanId());

        // Detach scopes
        $internalScope->detach();
        $internalSpan->end();
        $serverScope->detach();
        $serverSpan->end();

        $this->assertTraceStructure(
            $this->spanStorage,
            [
                [
                    'name' => 'HTTP GET /api/users',
                    'kind' => SpanKind::KIND_SERVER,
                    'attributes' => [],
                    'children' => [
                        [
                            'name' => 'processUserData',
                            'kind' => SpanKind::KIND_INTERNAL,
                            'attributes' => [],
                            'children' => [
                                [
                                    'name' => 'PDO::__construct',
                                    'kind' => SpanKind::KIND_CLIENT,
                                    'attributes' => [
                                        DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                                    ],
                                ],
                                [
                                    'name' => self::FILL_SUMMARY,
                                    'kind' => SpanKind::KIND_CLIENT,
                                    'attributes' => [
                                        DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                                    ],
                                ],
                                [
                                    'name' => 'PDO::prepare',
                                    'kind' => SpanKind::KIND_CLIENT,
                                    'attributes' => [
                                        DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                                    ],
                                ],
                                [
                                    'name' => 'SELECT technology',
                                    'kind' => SpanKind::KIND_CLIENT,
                                    'attributes' => [
                                        DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                                    ],
                                ],
                                [
                                    'name' => 'PDOStatement::fetchAll',
                                    'kind' => SpanKind::KIND_CLIENT,
                                    'attributes' => [
                                        DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]
        );
    }

    public function test_spans_follow_the_database_conventions(): void
    {
        $db = self::createDB();
        $db->exec($this->fillDB());
        $db->query("SELECT * FROM technology WHERE name = 'PHP' AND id IN (1, 2, 3)");

        /** @var ImmutableSpan $span */
        $span = $this->spanStorage->offsetGet(2);
        $attributes = $span->getAttributes()->toArray();

        $this->assertSame('SELECT technology', $span->getName());
        $this->assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        $this->assertSame('io.opentelemetry.contrib.php.pdo', $span->getInstrumentationScope()->getName());
        $this->assertSame(Version::VERSION_1_45_0->url(), $span->getInstrumentationScope()->getSchemaUrl());
        $this->assertSame('sqlite', $attributes[DbAttributes::DB_SYSTEM_NAME]);
        $this->assertSame('memory', $attributes[DbAttributes::DB_NAMESPACE]);
        $this->assertSame('SELECT technology', $attributes[DbAttributes::DB_QUERY_SUMMARY]);
        $this->assertSame('SELECT * FROM technology WHERE name = ? AND id IN (?)', $attributes[DbAttributes::DB_QUERY_TEXT]);
        $this->assertSame('PDO::query', $attributes[CodeAttributes::CODE_FUNCTION_NAME]);
        $this->assertArrayNotHasKey(DbAttributes::DB_OPERATION_NAME, $attributes);
        $this->assertArrayNotHasKey(DbAttributes::DB_COLLECTION_NAME, $attributes);
        $this->assertArrayNotHasKey(ErrorAttributes::ERROR_TYPE, $attributes);
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function test_literals_are_not_reported_for_exec(): void
    {
        $db = self::createDB();
        $db->exec($this->fillDB());

        $text = $this->spanStorage->offsetGet(1)->getAttributes()->get(DbAttributes::DB_QUERY_TEXT);
        $this->assertStringContainsString('VALUES', $text);
        $this->assertStringContainsString('(?, ?)', $text);
        $this->assertStringNotContainsString('PHP', $text);
        $this->assertStringNotContainsString('1993', $text);
        $this->assertStringNotContainsString('25', $text);
    }

    public function test_prepared_statement_reports_its_query_as_prepared(): void
    {
        $db = self::createDB();
        $db->exec($this->fillDB());

        $statement = $db->prepare("SELECT * FROM technology WHERE date > '1990-01-01' AND name = ?");
        $statement->execute(['PHP']);
        $statement->fetchAll();

        $prepare = $this->spanStorage->offsetGet(2);
        $this->assertSame('PDO::prepare', $prepare->getName());
        $this->assertSame("SELECT * FROM technology WHERE date > '1990-01-01' AND name = ?", $prepare->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
        $this->assertNull($prepare->getAttributes()->get(DbAttributes::DB_QUERY_SUMMARY));

        $execute = $this->spanStorage->offsetGet(3);
        $this->assertSame('SELECT technology', $execute->getName());
        $this->assertSame('SELECT technology', $execute->getAttributes()->get(DbAttributes::DB_QUERY_SUMMARY));
        $this->assertSame("SELECT * FROM technology WHERE date > '1990-01-01' AND name = ?", $execute->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
        $this->assertSame('PDOStatement::execute', $execute->getAttributes()->get(CodeAttributes::CODE_FUNCTION_NAME));

        $fetchAll = $this->spanStorage->offsetGet(4);
        $this->assertSame('PDOStatement::fetchAll', $fetchAll->getName());
        $this->assertNull($fetchAll->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
        $this->assertNull($fetchAll->getAttributes()->get(DbAttributes::DB_QUERY_SUMMARY));
    }

    public function test_rows_fetched_from_a_query_are_linked_to_it(): void
    {
        $db = self::createDB();
        $db->exec($this->fillDB());

        $statement = $db->query("SELECT * FROM technology WHERE name <> 'Java'");
        $this->assertNotFalse($statement);
        $this->assertCount(2, $statement->fetchAll());

        $query = $this->spanStorage->offsetGet(2);
        $fetchAll = $this->spanStorage->offsetGet(3);
        $this->assertSame('PDOStatement::fetchAll', $fetchAll->getName());
        $this->assertSame('sqlite', $fetchAll->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertCount(1, $fetchAll->getLinks());
        $this->assertEquals($query->getContext(), $fetchAll->getLinks()[0]->getSpanContext());
    }

    public function test_transaction_spans_name_their_operation(): void
    {
        $db = self::createDB();
        $db->beginTransaction();
        $db->commit();
        $db->beginTransaction();
        $db->rollBack();

        foreach ([1 => 'BEGIN', 2 => 'COMMIT', 3 => 'BEGIN', 4 => 'ROLLBACK'] as $index => $operation) {
            $span = $this->spanStorage->offsetGet($index);
            $this->assertSame($operation . ' memory', $span->getName());
            $this->assertSame($operation, $span->getAttributes()->get(DbAttributes::DB_OPERATION_NAME));
            $this->assertNull($span->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
            $this->assertNull($span->getAttributes()->get(DbAttributes::DB_QUERY_SUMMARY));
        }
    }

    public function test_error_that_is_thrown(): void
    {
        $db = self::createDB();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        try {
            $db->query("SELECT * FROM missing WHERE id = 'secret'");
            $this->fail('The query should have failed');
        } catch (PDOException) {
        }

        /** @var ImmutableSpan $span */
        $span = $this->spanStorage->offsetGet(1);
        $this->assertSame('SELECT missing', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame(PDOException::class, $span->getAttributes()->get(ErrorAttributes::ERROR_TYPE));
        // SQLite's own code for a generic error, which says more than SQLSTATE HY000 does.
        $this->assertSame('1', $span->getAttributes()->get(DbAttributes::DB_RESPONSE_STATUS_CODE));
        $this->assertSame('SELECT * FROM missing WHERE id = ?', $span->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));
        $this->assertCount(1, $span->getEvents());
        $this->assertSame('exception', $span->getEvents()[0]->getName());
    }

    public function test_error_that_is_not_thrown(): void
    {
        $db = self::createDB();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        $this->assertFalse($db->query('SELECT * FROM missing'));
        $this->assertFalse($db->exec('DELETE FROM missing'));
        $this->assertFalse($db->prepare('SELECT * FROM missing'));

        foreach ([1 => 'SELECT missing', 2 => 'DELETE missing', 3 => 'PDO::prepare'] as $index => $name) {
            /** @var ImmutableSpan $span */
            $span = $this->spanStorage->offsetGet($index);
            $this->assertSame($name, $span->getName());
            $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
            $this->assertStringContainsString('missing', $span->getStatus()->getDescription());
            $this->assertSame('1', $span->getAttributes()->get(DbAttributes::DB_RESPONSE_STATUS_CODE));
            $this->assertSame('1', $span->getAttributes()->get(ErrorAttributes::ERROR_TYPE));
            $this->assertCount(0, $span->getEvents());
        }
    }

    public function test_connection_that_fails(): void
    {
        try {
            new PDO('sqlite:/no/such/directory/database.sqlite');
            $this->fail('The connection should have failed');
        } catch (PDOException) {
        }

        /** @var ImmutableSpan $span */
        $span = $this->spanStorage->offsetGet(0);
        $this->assertSame('PDO::__construct', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame(PDOException::class, $span->getAttributes()->get(ErrorAttributes::ERROR_TYPE));
        $this->assertSame('sqlite', $span->getAttributes()->get(DbAttributes::DB_SYSTEM_NAME));
        $this->assertSame('/no/such/directory/database.sqlite', $span->getAttributes()->get(DbAttributes::DB_NAMESPACE));
    }

    public function test_mysql_connection(): void
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_mysql driver not available');
        }
        $host = getenv('MYSQL_HOST') ?: '127.0.0.1';

        try {
            $db = new PDO("mysql:host={$host};port=3306;dbname=otel_db;charset=utf8mb4", 'otel_user', 'otel_passwd', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (PDOException $e) {
            $this->markTestSkipped('MySQL is not available: ' . $e->getMessage());
        }
        $db->query('SELECT "a string", 1 FROM DUAL');

        try {
            $db->exec('SELECT * FROM otel_missing_table');
            $this->fail('The query should have failed');
        } catch (PDOException) {
        }

        foreach ($this->spanStorage as $span) {
            $attributes = $span->getAttributes()->toArray();
            $this->assertSame('mysql', $attributes[DbAttributes::DB_SYSTEM_NAME]);
            $this->assertSame('otel_db', $attributes[DbAttributes::DB_NAMESPACE]);
            $this->assertSame($host, $attributes[ServerAttributes::SERVER_ADDRESS]);
            $this->assertArrayNotHasKey(ServerAttributes::SERVER_PORT, $attributes, 'the default port is left out');
        }

        $this->assertSame('PDO::__construct', $this->spanStorage->offsetGet(0)->getName());
        $query = $this->spanStorage->offsetGet(1);
        $this->assertSame('SELECT DUAL', $query->getName());
        $this->assertSame('SELECT ?, ? FROM DUAL', $query->getAttributes()->get(DbAttributes::DB_QUERY_TEXT));

        $failed = $this->spanStorage->offsetGet(2);
        $this->assertSame('SELECT otel_missing_table', $failed->getName());
        // MySQL's code for a table that does not exist, in place of SQLSTATE 42S02.
        $this->assertSame('1146', $failed->getAttributes()->get(DbAttributes::DB_RESPONSE_STATUS_CODE));
        $this->assertSame(PDOException::class, $failed->getAttributes()->get(ErrorAttributes::ERROR_TYPE));
    }
}
