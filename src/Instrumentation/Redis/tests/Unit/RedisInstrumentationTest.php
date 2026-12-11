<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\Contrib\Instrumentation\Redis\Configuration\RedisConfiguration;
use OpenTelemetry\Contrib\Instrumentation\Redis\RedisInstrumentation;
use OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Fixtures\RecordingHookManager;
use PHPUnit\Framework\TestCase;
use Predis\Client;

final class RedisInstrumentationTest extends TestCase
{
    public function test_it_registers_the_hooks_of_the_installed_clients(): void
    {
        $hooks = new RecordingHookManager();

        (new RedisInstrumentation())->register($hooks, $this->configuration(new RedisConfiguration()), new Context());

        // Predis is a development dependency, so its hook is always loaded here.
        $this->assertTrue($hooks->has(Client::class . '::executeCommand'));
    }

    public function test_it_registers_the_hooks_without_configuration(): void
    {
        $hooks = new RecordingHookManager();

        (new RedisInstrumentation())->register($hooks, $this->configuration(null), new Context());

        $this->assertTrue($hooks->has(Client::class . '::executeCommand'));
    }

    public function test_it_registers_nothing_when_disabled(): void
    {
        $hooks = new RecordingHookManager();

        (new RedisInstrumentation())->register($hooks, $this->configuration(new RedisConfiguration(enabled: false)), new Context());

        $this->assertSame([], $hooks->hooked());
    }

    private function configuration(?RedisConfiguration $configuration): ConfigProperties
    {
        return new class($configuration) implements ConfigProperties {
            public function __construct(private readonly ?RedisConfiguration $configuration)
            {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return $id === RedisConfiguration::class ? $this->configuration : null;
            }
        };
    }
}
