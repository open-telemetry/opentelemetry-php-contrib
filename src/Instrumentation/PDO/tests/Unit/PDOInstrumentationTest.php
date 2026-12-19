<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\tests\Unit;

use OpenTelemetry\Contrib\Instrumentation\PDO\PDOInstrumentation;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class PDOInstrumentationTest extends TestCase
{
    /**
     * @dataProvider responseStatusCodeProvider
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/database/sql.md
     */
    public function test_response_status_code(array $errorInfo, string $system, ?string $expected): void
    {
        $method = new ReflectionMethod(PDOInstrumentation::class, 'responseStatusCode');

        $this->assertSame($expected, $method->invoke(null, $errorInfo, $system));
    }

    /**
     * @return array<string, array{array, string, ?string}>
     */
    public function responseStatusCodeProvider(): array
    {
        return [
            'postgresql uses the SQLSTATE' => [['42P01', 7, 'relation does not exist'], 'postgresql', '42P01'],
            'mysql uses the driver code' => [['42S02', 1146, "Table doesn't exist"], 'mysql', '1146'],
            'sqlite uses the driver code' => [['HY000', 1, 'no such table'], 'sqlite', '1'],
            'oracle formats the driver code as ORA-nnnnn' => [['42S02', 942, 'ORA-00942: table or view does not exist'], 'oracle.db', 'ORA-00942'],
            'no driver code falls back to the SQLSTATE' => [['HY000', null, null], 'mysql', 'HY000'],
            'no codes' => [[], 'mysql', null],
        ];
    }
}
