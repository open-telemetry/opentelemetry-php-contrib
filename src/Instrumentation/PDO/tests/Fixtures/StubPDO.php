<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Fixtures;

use PDO;
use PDOException;

/**
 * A connection to SQLite in memory that says it is another driver, for what can otherwise only be
 * seen with a server of that database.
 */
final class StubPDO extends PDO
{
    /**
     * @param string|null $driver the name of the driver, or null for a driver that does not give one
     * @param string|null $serverVersion the version of the server, or null for a driver that does not give one
     * @param array{string, int|string|null, string|null} $error what errorInfo() returns
     */
    public function __construct(
        private readonly ?string $driver,
        private readonly ?string $serverVersion = null,
        private readonly array $error = ['00000', null, null],
    ) {
        parent::__construct('sqlite::memory:');
    }

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        $value = match ($attribute) {
            PDO::ATTR_DRIVER_NAME => $this->driver,
            PDO::ATTR_SERVER_VERSION => $this->serverVersion,
            default => parent::getAttribute($attribute),
        };

        return $value ?? throw new PDOException('SQLSTATE[IM001]: Driver does not support this function');
    }

    #[\Override]
    public function errorInfo(): array
    {
        return $this->error;
    }
}
