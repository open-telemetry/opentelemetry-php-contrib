<?php

declare(strict_types=1);

use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\HookManagerInterface;
use OpenTelemetry\API\Logs\LoggerProviderInterface;
use OpenTelemetry\Contrib\Logs\Monolog\DefaultHandlerConfiguration;
use OpenTelemetry\Contrib\Logs\Monolog\Handler;
use OpenTelemetry\Contrib\Logs\Monolog\HandlerConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OpenTelemetry\Contrib\Logs\Monolog\DefaultHandlerConfiguration
 * @covers \OpenTelemetry\Contrib\Logs\Monolog\Handler::__construct
 */
class DefaultHandlerConfigurationTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->register(null);
    }

    public function test_defaults_before_anything_is_registered(): void
    {
        $this->assertSame(Handler::DEFAULT_MODE, DefaultHandlerConfiguration::get()->mode);
        $this->assertSame(Handler::DEFAULT_MODE, $this->modeOf(new Handler($this->createMock(LoggerProviderInterface::class), 100)));
    }

    public function test_handler_takes_the_configuration_that_was_registered(): void
    {
        $this->register(new HandlerConfiguration(mode: Handler::MODE_OTEL));

        $this->assertSame(Handler::MODE_OTEL, DefaultHandlerConfiguration::get()->mode);
        $this->assertSame(Handler::MODE_OTEL, $this->modeOf(new Handler($this->createMock(LoggerProviderInterface::class), 100)));
    }

    public function test_configuration_given_to_the_handler_wins(): void
    {
        $this->register(new HandlerConfiguration(mode: Handler::MODE_OTEL));

        $handler = new Handler($this->createMock(LoggerProviderInterface::class), 100, true, null, new HandlerConfiguration(mode: Handler::MODE_PSR3));

        $this->assertSame(Handler::MODE_PSR3, $this->modeOf($handler));
    }

    public function test_defaults_when_no_configuration_was_loaded(): void
    {
        $this->register(new HandlerConfiguration(mode: Handler::MODE_OTEL));
        $this->register(null);

        $this->assertSame(Handler::DEFAULT_MODE, DefaultHandlerConfiguration::get()->mode);
    }

    private function register(?HandlerConfiguration $configuration): void
    {
        $properties = $this->createMock(ConfigProperties::class);
        $properties->method('get')->willReturnCallback(
            static fn (string $id): ?HandlerConfiguration => $id === HandlerConfiguration::class ? $configuration : null,
        );

        (new DefaultHandlerConfiguration())->register($this->createMock(HookManagerInterface::class), $properties, new Context());
    }

    private function modeOf(Handler $handler): string
    {
        $config = (new ReflectionProperty(Handler::class, 'config'))->getValue($handler);
        $this->assertInstanceOf(HandlerConfiguration::class, $config);

        return $config->mode;
    }
}
