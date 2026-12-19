<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Integration\Fixtures;

use PDO;
use PDOStatement;

/**
 * Overrides the instrumented methods and calls the parent, as wrappers that add logging do.
 */
class PdoSubclass extends PDO
{
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return parent::query($query);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec($statement);
    }
}
