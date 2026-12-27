<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\MongoDB\tests\Unit;

use OpenTelemetry\Contrib\Instrumentation\MongoDB\MongoDBWriteErrors;
use PHPUnit\Framework\TestCase;

final class MongoDBWriteErrorsTest extends TestCase
{
    /**
     * @dataProvider replyProvider
     */
    public function test_from_reply(object $reply, ?string $description, ?string $code): void
    {
        $writeErrors = MongoDBWriteErrors::fromReply($reply);

        self::assertSame($description, $writeErrors?->description);
        self::assertSame($code, $writeErrors?->code);
    }

    /**
     * @return iterable<string, array{object, ?string, ?string}>
     */
    public static function replyProvider(): iterable
    {
        yield 'no errors' => [(object) ['ok' => 1, 'n' => 1], null, null];
        yield 'empty writeErrors' => [(object) ['ok' => 1, 'n' => 1, 'writeErrors' => []], null, null];
        yield 'one write error' => [
            (object) ['ok' => 1, 'n' => 0, 'writeErrors' => [
                (object) ['index' => 0, 'code' => 11000, 'errmsg' => 'E11000 duplicate key error dup key: { email: "a@example.com" }'],
            ]],
            '1 write error',
            '11000',
        ];
        yield 'several write errors' => [
            (object) ['ok' => 1, 'n' => 1, 'writeErrors' => [
                (object) ['index' => 0, 'code' => 11000, 'errmsg' => 'E11000 duplicate key error'],
                (object) ['index' => 2, 'code' => 121, 'errmsg' => 'Document failed validation'],
            ]],
            '2 write errors',
            '11000',
        ];
        yield 'write error without code or errmsg' => [
            (object) ['ok' => 1, 'writeErrors' => [(object) ['index' => 0]]],
            '1 write error',
            null,
        ];
        yield 'write concern error' => [
            (object) ['ok' => 1, 'n' => 1, 'writeConcernError' => (object) ['code' => 64, 'errmsg' => 'waiting for replication timed out']],
            'Write concern error',
            '64',
        ];
        yield 'write concern error without code or errmsg' => [
            (object) ['ok' => 1, 'writeConcernError' => (object) []],
            'Write concern error',
            null,
        ];
        yield 'write errors take precedence over a write concern error' => [
            (object) ['ok' => 1, 'writeErrors' => [(object) ['code' => 11000]], 'writeConcernError' => (object) ['code' => 64]],
            '1 write error',
            '11000',
        ];
    }
}
