<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\Contrib\Instrumentation\Redis\Batch;
use OpenTelemetry\Contrib\Instrumentation\Redis\Command;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/redis.md
 */
final class BatchTest extends TestCase
{
    public function test_the_same_command_is_named_after_the_type(): void
    {
        $batch = new Batch(Batch::PIPELINE, [new Command('set', ['a', '1']), new Command('SET', ['b', '2'])]);

        $this->assertSame('PIPELINE SET', $batch->name());
        $this->assertSame(2, $batch->batchSize());
        $this->assertSame('SET a ?; SET b ?', $batch->queryText());
    }

    public function test_different_commands_are_named_by_the_type_alone(): void
    {
        $batch = new Batch(Batch::MULTI, [new Command('set', ['a', '1']), new Command('incr', ['b'])]);

        $this->assertSame('MULTI', $batch->name());
        $this->assertSame(2, $batch->batchSize());
        $this->assertSame('SET a ?; INCR b', $batch->queryText());
    }

    public function test_one_command_is_reported_as_that_command(): void
    {
        $batch = new Batch(Batch::PIPELINE, [new Command('evalsha', ['abc123'])]);

        $this->assertSame('EVALSHA', $batch->name());
        $this->assertNull($batch->batchSize());
        $this->assertSame('abc123', $batch->storedProcedureName());
    }

    public function test_an_empty_batch_has_size_zero(): void
    {
        $batch = new Batch(Batch::PIPELINE, []);

        $this->assertSame('PIPELINE', $batch->name());
        $this->assertSame(0, $batch->batchSize());
        $this->assertSame('', $batch->queryText());
    }

    public function test_query_text_shows_the_first_commands(): void
    {
        $batch = new Batch(Batch::PIPELINE, array_fill(0, 20, new Command('ping')));

        $this->assertSame(implode('; ', array_fill(0, 16, 'PING')) . '; ...', $batch->queryText());
        $this->assertSame(20, $batch->batchSize());
    }

    public function test_only_the_commands_shown_are_kept(): void
    {
        $batch = Batch::of(Batch::MULTI, [new Command('set', ['a', '1'])], 5, 'SET');

        $this->assertSame('MULTI SET', $batch->name());
        $this->assertSame(5, $batch->batchSize());
        $this->assertSame('SET a ?; ...', $batch->queryText());
        $this->assertNull($batch->storedProcedureName());
    }
}
