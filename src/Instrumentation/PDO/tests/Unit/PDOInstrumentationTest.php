<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\tests\Unit;

use OpenTelemetry\Contrib\Instrumentation\PDO\PDOInstrumentation;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Throwable;

class PDOInstrumentationTest extends TestCase
{
    /**
     * @dataProvider responseStatusCodeProvider
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/database/sql.md
     */
    public function test_response_status_code(Throwable $exception, string $system, ?string $expected): void
    {
        $method = new ReflectionMethod(PDOInstrumentation::class, 'responseStatusCode');

        $this->assertSame($expected, $method->invoke(null, $exception, $system));
    }

    /**
     * @return array<string, array{Throwable, string, ?string}>
     */
    public function responseStatusCodeProvider(): array
    {
        return [
            'postgresql uses the SQLSTATE' => [self::pdoException(['42P01', 7, 'relation does not exist']), 'postgresql', '42P01'],
            'mysql uses the driver code' => [self::pdoException(['42S02', 1146, "Table doesn't exist"]), 'mysql', '1146'],
            'sqlite uses the driver code' => [self::pdoException(['HY000', 1, 'no such table']), 'sqlite', '1'],
            'no driver code falls back to the SQLSTATE' => [self::pdoException(['HY000', null, null]), 'mysql', 'HY000'],
            'no error information' => [self::pdoException(null), 'mysql', null],
            'not a PDOException' => [new RuntimeException('boom'), 'mysql', null],
        ];
    }

    private static function pdoException(?array $errorInfo): PDOException
    {
        $exception = new PDOException('failed');
        $exception->errorInfo = $errorInfo;

        return $exception;
    }
}
