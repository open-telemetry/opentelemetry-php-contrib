<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Unit;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Contrib\Instrumentation\PDO\PDOTracker;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\TestUtils\TestState;
use PHPUnit\Framework\TestCase;

class PDOAttributeTrackerTest extends TestCase
{
    // The connections these tests make are instrumented, and their spans are not for the next test.
    use TestState;

    public function testPdoCanBeTracked(): void
    {
        $dsn = 'sqlite::memory:';
        $pdo = new \PDO($dsn);

        $objectMap = new PDOTracker();
        $objectMap->trackPdoAttributes($pdo, $dsn);
        $attributes = $objectMap->trackedAttributesForPdo($pdo);
        $span = Span::getInvalid();

        /** @psalm-suppress InvalidArgument */
        $this->assertContains(DbAttributes::DB_SYSTEM_NAME, array_keys($attributes));
        /** @psalm-suppress InvalidArgument */
        $this->assertContains(DbAttributes::DB_NAMESPACE, array_keys($attributes));
        /** @psalm-suppress InvalidArrayAccess */
        $this->assertSame('memory', $attributes[DbAttributes::DB_NAMESPACE]);

        $stmt = $pdo->prepare('SELECT NULL LIMIT 0;');
        $objectMap->trackStatement($stmt, $pdo, $span->getContext());
        $attributes = $objectMap->trackedAttributesForStatement($stmt);

        /** @psalm-suppress InvalidArgument */
        $this->assertContains(DbAttributes::DB_SYSTEM_NAME, array_keys($attributes));
        /** @psalm-suppress InvalidArrayAccess */
        $this->assertEquals('sqlite', $attributes[DbAttributes::DB_SYSTEM_NAME]);
        $this->assertSame($span->getContext(), $objectMap->getSpanForPreparedStatement($stmt));
    }
}
