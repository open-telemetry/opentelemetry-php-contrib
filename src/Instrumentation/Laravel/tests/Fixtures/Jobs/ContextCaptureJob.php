<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Fixtures\Jobs;

use Illuminate\Contracts\Events\Dispatcher;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Tests\Contrib\Instrumentation\Laravel\Fixtures\Events\ContextObserved;

/**
 * Laravel's queue worker creates the job and calls handle().
 *
 * @psalm-suppress UnusedClass
 */
class ContextCaptureJob
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function handle(Dispatcher $dispatcher): void
    {
        // Emit the current context.
        $dispatcher->dispatch(new ContextObserved(Context::getCurrent()));
    }
}
