<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Unit;

use OpenTelemetry\Contrib\Instrumentation\PDO\PDOTracker;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\Tests\Instrumentation\PDO\Fixtures\StubPDO;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PDOTrackerTest extends TestCase
{
    // The connections these tests make are instrumented, and their spans are not for the next test.
    use TestState;

    /**
     * @param array<string, int|string> $expectedAttributes
     */
    #[DataProvider('dsnProvider')]
    public function testAttributesFromDsn(string $dsn, array $expectedAttributes): void
    {
        $attributes = PDOTracker::attributesFromDsn($dsn);
        ksort($attributes);
        ksort($expectedAttributes);

        $this->assertSame($expectedAttributes, $attributes);
    }

    /**
     * @return array<string, array{string, array<string, int|string>}>
     */
    public static function dsnProvider(): array
    {
        return [
            'default port is left out' => [
                'mysql:host=localhost;port=3306;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'another port is kept' => [
                'mysql:host=example.com;port=3307;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => 'example.com',
                    ServerAttributes::SERVER_PORT => 3307,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'host but no port' => [
                'mysql:host=localhost;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'host and port without their names' => [
                'mysql:127.0.0.1:3308;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => '127.0.0.1',
                    ServerAttributes::SERVER_PORT => 3308,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'host without its name' => [
                'mysql:localhost;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'no host' => [
                'mysql:dbname=test;charset=utf8',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'port but no host' => [
                'mysql:dbname=test;port=3307;charset=utf8',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_PORT => 3307,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'unix socket' => [
                'mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => '/var/run/mysqld/mysqld.sock',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'credentials are not read' => [
                'mysql:host=localhost;dbname=test;user=root;password=secret',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'PostgreSQL' => [
                'pgsql:host=localhost;port=5433;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'postgresql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    ServerAttributes::SERVER_PORT => 5433,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'PostgreSQL with its default port' => [
                'pgsql:host=localhost;port=5432;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'postgresql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'PostgreSQL with spaces between parameters' => [
                'pgsql:host=db.example.com port=6432 dbname=test user=app password=secret',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'postgresql',
                    ServerAttributes::SERVER_ADDRESS => 'db.example.com',
                    ServerAttributes::SERVER_PORT => 6432,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'SQLite file' => [
                'sqlite:/path/to/database.sqlite',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                    DbAttributes::DB_NAMESPACE => '/path/to/database.sqlite',
                ],
            ],
            'SQLite in memory' => [
                'sqlite::memory:',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                    DbAttributes::DB_NAMESPACE => 'memory',
                ],
            ],
            'SQLite temporary database' => [
                'sqlite:',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'sqlite',
                ],
            ],
            'Oracle' => [
                'oci:host=localhost;port=1522;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'oracle.db',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    ServerAttributes::SERVER_PORT => 1522,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'Oracle connect string' => [
                'oci:dbname=//db.example.com:1522/orders;charset=AL32UTF8',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'oracle.db',
                    ServerAttributes::SERVER_ADDRESS => 'db.example.com',
                    ServerAttributes::SERVER_PORT => 1522,
                    DbAttributes::DB_NAMESPACE => 'orders',
                ],
            ],
            'Oracle service name' => [
                'oci:dbname=orders',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'oracle.db',
                    DbAttributes::DB_NAMESPACE => 'orders',
                ],
            ],
            'SQL Server with its default port' => [
                'sqlsrv:Server=localhost,1433;Database=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'microsoft.sql_server',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'SQL Server with another port' => [
                'sqlsrv:Server=tcp:db.example.com,1444;Database=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'microsoft.sql_server',
                    ServerAttributes::SERVER_ADDRESS => 'db.example.com',
                    ServerAttributes::SERVER_PORT => 1444,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'SQL Server named instance' => [
                'sqlsrv:Server=db.example.com\\reports;Database=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'microsoft.sql_server',
                    ServerAttributes::SERVER_ADDRESS => 'db.example.com',
                    DbAttributes::DB_NAMESPACE => 'reports|test',
                ],
            ],
            'a driver for more than one database' => [
                'dblib:host=db.example.com:1433;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'other_sql',
                    ServerAttributes::SERVER_ADDRESS => 'db.example.com',
                    ServerAttributes::SERVER_PORT => 1433,
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'a driver that is not known' => [
                'cubrid:host=localhost;port=33000;dbname=demodb',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'other_sql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    ServerAttributes::SERVER_PORT => 33000,
                    DbAttributes::DB_NAMESPACE => 'demodb',
                ],
            ],
            'parameter that is empty' => [
                'mysql:host=localhost;;dbname=test;',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    ServerAttributes::SERVER_ADDRESS => 'localhost',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'parameter without a value' => [
                'mysql:host=;port=;dbname=test',
                [
                    DbAttributes::DB_SYSTEM_NAME => 'mysql',
                    DbAttributes::DB_NAMESPACE => 'test',
                ],
            ],
            'an alias for a DSN' => ['mydb', []],
            'no DSN' => ['', []],
        ];
    }

    public function testConnectionMadeBeforeTheHooksIsKnownByItsDriver(): void
    {
        $tracker = new PDOTracker();

        $this->assertSame([DbAttributes::DB_SYSTEM_NAME => 'sqlite'], $tracker->trackedAttributesForPdo(new \PDO('sqlite::memory:')));
    }

    public function testDriverThatDoesNotGiveItsNameIsKnownByItsDsn(): void
    {
        $tracker = new PDOTracker();

        $this->assertSame(
            [DbAttributes::DB_SYSTEM_NAME => 'postgresql', ServerAttributes::SERVER_ADDRESS => 'db.example', DbAttributes::DB_NAMESPACE => 'test'],
            $tracker->trackPdoAttributes(new StubPDO(null), 'pgsql:host=db.example;port=5432;dbname=test'),
        );
        $this->assertSame([DbAttributes::DB_SYSTEM_NAME => 'other_sql'], $tracker->trackPdoAttributes(new StubPDO(null), 'mydb'));
    }

    public function testMariaDbIsToldApartByTheVersionOfTheServer(): void
    {
        $tracker = new PDOTracker();
        $dsn = 'mysql:host=db.example;port=3306';

        $this->assertSame(
            [DbAttributes::DB_SYSTEM_NAME => 'mariadb', ServerAttributes::SERVER_ADDRESS => 'db.example'],
            $tracker->trackPdoAttributes(new StubPDO('mysql', '5.5.5-10.11.6-MariaDB-1:10.11.6+maria~ubu2204'), $dsn),
        );
        $this->assertSame(
            [DbAttributes::DB_SYSTEM_NAME => 'mysql', ServerAttributes::SERVER_ADDRESS => 'db.example'],
            $tracker->trackPdoAttributes(new StubPDO('mysql', '8.4.3'), $dsn),
        );
    }

    public function testServerThatDoesNotGiveItsVersionIsMySql(): void
    {
        $tracker = new PDOTracker();

        $this->assertSame(
            [DbAttributes::DB_SYSTEM_NAME => 'mysql', ServerAttributes::SERVER_ADDRESS => 'db.example'],
            $tracker->trackPdoAttributes(new StubPDO('mysql'), 'mysql:host=db.example'),
        );
    }

    public function testStatementThatIsNotTrackedHasItsLiteralsReplaced(): void
    {
        $tracker = new PDOTracker();
        $statement = (new \PDO('sqlite::memory:'))->query("SELECT 'secret'");
        $this->assertInstanceOf(\PDOStatement::class, $statement);

        $this->assertSame([], $tracker->trackedAttributesForStatement($statement));
        $this->assertNull($tracker->getSpanForPreparedStatement($statement));
        $this->assertSame('SELECT ?', $tracker->queryForStatement($statement, 'sqlite')->text);
    }
}
