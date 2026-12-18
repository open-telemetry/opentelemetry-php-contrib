<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

/**
 * What a client asks of Redis, described the way the Redis semantic conventions report it. An
 * instrumentation turns a client's call into one of these, and {@see RedisTracer} turns it into a
 * span.
 *
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/redis.md
 */
interface Operation
{
    /**
     * `db.operation.name`, which is also the span name: the command, such as `GET`.
     *
     * @return non-empty-string
     */
    public function name(): string;

    /**
     * `db.query.text`: the command as the Redis CLI would take it, with its values redacted.
     */
    public function queryText(): string;

    /**
     * `db.operation.batch.size`, or null for an operation that is not a batch.
     */
    public function batchSize(): ?int;

    /**
     * `db.stored_procedure.name`: the Lua script or function the operation runs, if it runs one.
     */
    public function storedProcedureName(): ?string;
}
