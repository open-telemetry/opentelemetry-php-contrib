<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use OpenTelemetry\Contrib\Instrumentation\Laravel\Contracts\Queue\TracingParent;
use Psr\Log\LoggerInterface;

class DummyJob implements ShouldQueue, TracingParent
{
    use Queueable;

    /** @psalm-suppress UnusedProperty */
    private string $name;

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(string $name)
    {
        $this->name = $name;
    }

    /** @psalm-suppress PossiblyUnusedMethod */
    public function handle(LoggerInterface $logger): void
    {
        $logger->info("Task: {$this->name}");
    }
}
