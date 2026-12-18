<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use OpenTelemetry\Context\ContextStorageScopeInterface;

/**
 * A call that is reported as a span, with what was read from the client when it started.
 *
 * @internal
 */
final class ReportedCall
{
    /**
     * @param ContextStorageScopeInterface $scope the scope of the span
     * @param bool $recording whether the span is recorded. Nothing is read from the client for one that is not.
     * @param string|null $errorBefore the client's last error before the call
     * @param bool $endpointKnown whether the client knew its server before the call
     * @param bool $clearsQueue whether the call, when it succeeds, drops the commands the client has queued
     */
    public function __construct(
        public readonly ContextStorageScopeInterface $scope,
        public readonly bool $recording,
        public readonly ?string $errorBefore,
        public readonly bool $endpointKnown,
        public readonly bool $clearsQueue,
    ) {
    }
}
