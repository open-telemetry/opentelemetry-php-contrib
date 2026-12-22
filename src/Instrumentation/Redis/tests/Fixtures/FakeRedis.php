<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

/**
 * A client with the shape of phpredis: a method per command, and methods that are not commands. The instrumentation
 * finds the methods by reflection, and the tests never call them.
 */
class FakeRedis
{
    public int $mode = 0;
    public ?string $lastError = null;
    public bool $connected = true;
    /** Connects when it sends its first command, as phpredis does when it is given its server on construction. */
    public bool $lazy = false;
    public bool $sent = false;
    public int $lastErrorReads = 0;

    public function get(string $key): ?string
    {
        return null;
    }

    public function set(string $key, string $value): bool
    {
        return true;
    }

    public function delete(string $key): int
    {
        return 1;
    }

    public function sContains(string $key, string $member): bool
    {
        return true;
    }

    public function sendEcho(string $message): string
    {
        return $message;
    }

    public function reset(): bool
    {
        return true;
    }

    public function rawCommand(string $command, mixed ...$arguments): mixed
    {
        return null;
    }

    public function exec(): array
    {
        return [];
    }

    public function discard(): bool
    {
        return true;
    }

    public function multi(): static
    {
        return $this;
    }

    public function pipeline(): static
    {
        return $this;
    }

    public function subscribe(array $channels): bool
    {
        return true;
    }

    public function connect(string $host): bool
    {
        return true;
    }

    public function getMode(): int
    {
        return $this->mode;
    }

    public function getLastError(): ?string
    {
        $this->lastErrorReads++;

        return $this->lastError;
    }

    public function _prefix(string $key): string
    {
        return $key;
    }

    public static function version(): string
    {
        return '1.0.0';
    }
}
