<?php

declare(strict_types=1);

namespace OpenTelemetry\TestUtils;

use LogicException;
use Nevay\SPI\ServiceLoader;
use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\SDK\Common\Export\InMemoryStorageManager;
use OpenTelemetry\SDK\SdkAutoloader;
use OpenTelemetry\TestUtils\ComponentProvider\InMemoryLogRecordExporter;
use OpenTelemetry\TestUtils\ComponentProvider\InMemoryMetricsExporter;
use OpenTelemetry\TestUtils\ComponentProvider\InMemorySpanExporter;

/**
 * Loads the SDK through its autoloader with in-memory exporters, so that tests can read what was
 * exported from {@see InMemoryStorageManager}.
 *
 * Used by `bootstrap-phpunit.php` and by {@see PHPUnit\Extension}.
 */
final class InMemorySdk
{
    /**
     * The environment the SDK is loaded with.
     *
     * The exporters capture telemetry in memory. The simple processors export it at once, where the
     * default batch processors would keep it buffered. `OTEL_PHP_AUTOLOAD_ENABLED` is a pre-requisite
     * of the SDK autoloader.
     */
    public const ENVIRONMENT = [
        'OTEL_TRACES_EXPORTER' => 'memory',
        'OTEL_METRICS_EXPORTER' => 'memory',
        'OTEL_LOGS_EXPORTER' => 'memory',
        'OTEL_PHP_LOGS_PROCESSOR' => 'simple',
        'OTEL_PHP_TRACES_PROCESSOR' => 'simple',
        'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
    ];

    /** @var array<string, string>|null the environment the SDK was loaded with, once it is loaded */
    private static ?array $booted = null;

    /**
     * Any other OTEL_* variable has to be set before this is called.
     *
     * The SDK is loaded once. A later call does nothing, unless it asks for values other than those
     * the SDK was loaded with, which it cannot have.
     *
     * @param array<string, string> $environment Values to use in place of those in {@see self::ENVIRONMENT}
     *
     * @throws LogicException when the SDK is already loaded with other values than those asked for
     */
    public static function boot(array $environment = []): void
    {
        if (self::$booted !== null) {
            $refused = array_diff_assoc($environment, self::$booted);
            if ($refused !== []) {
                $variable = array_key_first($refused);

                throw new LogicException(sprintf(
                    'The SDK is already loaded with %s=%s, and cannot be loaded again with %1$s=%s.'
                    . ' bootstrap-phpunit.php loads it with the default values, before the extension is given its parameters.',
                    $variable,
                    self::$booted[$variable] ?? '',
                    $refused[$variable],
                ));
            }

            return;
        }

        // For tests that wish to capture in-memory data when using the OTEL_CONFIG_FILE.
        ServiceLoader::register(ComponentProvider::class, InMemoryLogRecordExporter::class);
        ServiceLoader::register(ComponentProvider::class, InMemoryMetricsExporter::class);
        ServiceLoader::register(ComponentProvider::class, InMemorySpanExporter::class);

        // The SDK reads $_SERVER before getenv(), so a variable of the real environment would
        // otherwise win over putenv().
        $environment = array_replace(self::ENVIRONMENT, $environment);
        foreach ($environment as $variable => $value) {
            putenv("{$variable}={$value}");
            $_SERVER[$variable] = $value;
        }

        // Finally, ensure that the SDK loads with the updated env vars and SPI test components.
        SdkAutoloader::autoload();

        // Only now: a call after one that failed tries again.
        self::$booted = $environment;
    }

    /**
     * Empties the in-memory log, metric and span storage.
     */
    public static function reset(): void
    {
        InMemoryStorageManager::logs()->exchangeArray([]);
        InMemoryStorageManager::metrics()->exchangeArray([]);
        InMemoryStorageManager::spans()->exchangeArray([]);
    }
}
