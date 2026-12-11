<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\MongoDB\tests\Unit;

use OpenTelemetry\Contrib\Instrumentation\MongoDB\MongoDBCollectionExtractor;
use PHPUnit\Framework\TestCase;

final class MongoDBCollectionExtractorTest extends TestCase
{
    /**
     * @dataProvider commandProvider
     */
    public function test_extract(object $command, ?string $expected): void
    {
        self::assertSame($expected, MongoDBCollectionExtractor::extract($command));
    }

    /**
     * @return iterable<string, array{object, ?string}>
     */
    public static function commandProvider(): iterable
    {
        yield 'first field' => [(object) ['aggregate' => 'coll', 'find' => 'coll2'], 'coll'];
        yield 'getMore' => [(object) ['getMore' => 1957537904848325031, 'collection' => 'coll', 'batchSize' => 10], 'coll'];
        yield 'getMore without collection' => [(object) ['getMore' => 1957537904848325031], null];
        yield 'non-string first value' => [(object) ['listCollections' => 1], null];
        yield 'explain' => [(object) ['explain' => (object) ['find' => 'coll', 'filter' => (object) []], 'verbosity' => 'queryPlanner'], 'coll'];
        yield 'explain of a command without collection' => [(object) ['explain' => (object) ['listCollections' => 1]], null];
    }
}
