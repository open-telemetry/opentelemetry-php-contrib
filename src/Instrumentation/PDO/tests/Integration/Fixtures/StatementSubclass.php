<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Integration\Fixtures;

use PDOStatement;

/** @psalm-suppress MissingTemplateParam */
class StatementSubclass extends PDOStatement
{
    public function execute(?array $params = null): bool
    {
        return parent::execute($params);
    }
}
