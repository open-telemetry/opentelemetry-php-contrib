<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\Contrib\Instrumentation\Redis\Batch;
use OpenTelemetry\Contrib\Instrumentation\Redis\BatchBuilder;
use PHPUnit\Framework\TestCase;

final class BatchBuilderTest extends TestCase
{
    public function test_it_builds_the_batch_of_its_commands(): void
    {
        $builder = new BatchBuilder();
        $builder->add('set', ['a', '1']);
        $builder->add('incr', ['a']);

        $batch = $builder->build(Batch::MULTI);

        $this->assertSame('MULTI', $batch->name());
        $this->assertSame(2, $batch->batchSize());
        $this->assertSame('SET a ?; INCR a', $batch->queryText());
    }

    public function test_the_same_command_names_the_batch(): void
    {
        $builder = new BatchBuilder();
        $builder->add('set', ['a', '1']);
        $builder->add(' SET ', ['b', '2']);

        $this->assertSame('PIPELINE SET', $builder->build(Batch::PIPELINE)->name());
    }

    public function test_one_command_is_reported_as_that_command(): void
    {
        $builder = new BatchBuilder();
        $builder->add('evalsha', ['abc123']);

        $batch = $builder->build(Batch::PIPELINE);

        $this->assertSame('EVALSHA', $batch->name());
        $this->assertNull($batch->batchSize());
        $this->assertSame('abc123', $batch->storedProcedureName());
    }

    public function test_an_empty_batch(): void
    {
        $batch = (new BatchBuilder())->build(Batch::PIPELINE);

        $this->assertSame('PIPELINE', $batch->name());
        $this->assertSame(0, $batch->batchSize());
        $this->assertSame('', $batch->queryText());
    }

    public function test_a_large_batch_is_counted_and_named_without_being_kept(): void
    {
        $builder = new BatchBuilder();
        $before = memory_get_usage();
        for ($i = 0; $i < 100000; $i++) {
            $builder->add('set', ['key:' . $i, str_repeat('v', 100)]);
        }
        $used = memory_get_usage() - $before;

        $batch = $builder->build(Batch::PIPELINE);

        $this->assertSame('PIPELINE SET', $batch->name());
        $this->assertSame(100000, $batch->batchSize());
        $this->assertSame(16, substr_count($batch->queryText(), 'SET key:'));
        $this->assertStringEndsWith('; ...', $batch->queryText());
        // Kept in full, the commands would take megabytes.
        $this->assertLessThan(100000, $used);
    }

    public function test_a_different_command_after_those_shown_is_noticed(): void
    {
        $builder = new BatchBuilder();
        for ($i = 0; $i < 20; $i++) {
            $builder->add('set', ['key', 'value']);
        }
        $builder->add('get', ['key']);

        $this->assertSame('PIPELINE', $builder->build(Batch::PIPELINE)->name());
    }
}
