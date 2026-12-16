<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures;

use Closure;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use Throwable;

/**
 * Keeps the hooks it is given, so that a test can call them as the extension would.
 */
final class RecordingHookManager implements HookManagerInterface
{
    /** @var array<string, array{?Closure, ?Closure}> */
    private array $hooks = [];

    #[\Override]
    public function hook(?string $class, string $function, ?Closure $preHook = null, ?Closure $postHook = null): void
    {
        $this->hooks[$class . '::' . $function] = [$preHook, $postHook];
    }

    /**
     * @return list<string> the hooked methods, as `Class::method`
     */
    public function hooked(): array
    {
        return array_keys($this->hooks);
    }

    public function has(string $method): bool
    {
        return isset($this->hooks[$method]);
    }

    /**
     * @param string|null $calledOn the class whose method runs, when it is a subclass that overrides the hooked one
     */
    public function pre(string $method, mixed $target, array $params = [], ?string $calledOn = null): void
    {
        [$class, $function] = explode('::', $method);
        $hook = $this->hooks[$method][0] ?? null;
        if ($hook !== null) {
            $hook($target, $params, $calledOn ?? $class, $function, '/app/index.php', 12);
        }
    }

    public function post(string $method, mixed $target, array $params = [], mixed $result = null, ?Throwable $exception = null): void
    {
        $hook = $this->hooks[$method][1] ?? null;
        if ($hook !== null) {
            $hook($target, $params, $result, $exception);
        }
    }
}
