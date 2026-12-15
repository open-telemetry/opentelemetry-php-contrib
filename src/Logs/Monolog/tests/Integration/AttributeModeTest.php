<?php

declare(strict_types=1);

namespace Integration;

use PHPUnit\Framework\TestCase;

/**
 * The mode in the environment or in a configuration file reaches a handler that the application
 * makes, through the SDK autoloader and the components this package registers with it.
 *
 * @coversNothing
 */
class AttributeModeTest extends TestCase
{
    public function test_mode_is_psr3_by_default(): void
    {
        $this->assertSame(['context', 'context.foo'], $this->attributes(['OTEL_PHP_AUTOLOAD_ENABLED' => 'true']));
    }

    public function test_mode_is_read_from_the_environment(): void
    {
        $this->assertSame(['foo'], $this->attributes(['OTEL_PHP_AUTOLOAD_ENABLED' => 'true', 'OTEL_PHP_MONOLOG_ATTRIB_MODE' => 'otel']));
    }

    public function test_mode_that_is_not_known_is_the_default(): void
    {
        $this->assertSame(['context', 'context.foo'], $this->attributes(['OTEL_PHP_AUTOLOAD_ENABLED' => 'true', 'OTEL_PHP_MONOLOG_ATTRIB_MODE' => 'other']));
    }

    public function test_mode_is_not_read_without_the_sdk_autoloader(): void
    {
        $this->assertSame(['context', 'context.foo'], $this->attributes(['OTEL_PHP_MONOLOG_ATTRIB_MODE' => 'otel']));
    }

    public function test_mode_is_read_from_a_configuration_file(): void
    {
        $this->assertSame(['foo'], $this->attributes([
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_CONFIG_FILE' => dirname(__DIR__) . '/Fixtures/attribute-mode-otel.yaml',
        ]));
    }

    /**
     * With a configuration file, the SDK reads the configuration of instrumentations from it alone.
     */
    public function test_environment_is_not_read_with_a_configuration_file(): void
    {
        $this->assertSame(['context', 'context.foo'], $this->attributes([
            'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
            'OTEL_CONFIG_FILE' => dirname(__DIR__) . '/Fixtures/no-monolog.yaml',
            'OTEL_PHP_MONOLOG_ATTRIB_MODE' => 'otel',
        ]));
    }

    /**
     * @param array<string, string> $environment the OTEL_* variables of the process
     * @return list<string> the names of the attributes of a record logged with `['foo' => 'bar']`
     */
    private function attributes(array $environment): array
    {
        $inherited = array_filter(
            getenv(),
            static fn (string $name): bool => !str_starts_with($name, 'OTEL_'),
            ARRAY_FILTER_USE_KEY,
        );
        $environment += [
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/log-with-the-sdk-autoloader.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $inherited + $environment,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors . $output);

        $attributes = json_decode($output, true);
        $this->assertIsArray($attributes, $output);

        return array_values($attributes);
    }
}
