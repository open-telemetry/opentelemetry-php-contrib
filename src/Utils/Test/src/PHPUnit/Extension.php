<?php

declare(strict_types=1);

namespace OpenTelemetry\TestUtils\PHPUnit;

use InvalidArgumentException;
use OpenTelemetry\TestUtils\InMemorySdk;
use PHPUnit\Event\Subscriber;
use PHPUnit\Runner\Extension\Extension as PHPUnitExtension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Loads the SDK with in-memory exporters before the tests run, and empties the in-memory storage
 * after each test. Needs PHPUnit 10 or later.
 *
 * ```xml
 * <extensions>
 *   <bootstrap class="OpenTelemetry\TestUtils\PHPUnit\Extension"/>
 * </extensions>
 * ```
 *
 * PHPUnit 10 calls data providers before it loads extensions, and PHPUnit 11 and later after. With
 * PHPUnit 10, a data provider that uses the SDK needs `bootstrap-phpunit.php` as the `bootstrap`
 * file as well, which loads the SDK earlier. The two can be used together.
 *
 * Parameters:
 * - any name of {@see InMemorySdk::ENVIRONMENT}: the value to load the SDK with in place of the default
 * - `resetStorage`: `false` to keep what was exported from one test to the next
 */
final class Extension implements PHPUnitExtension
{
    public const RESET_STORAGE = 'resetStorage';

    #[\Override]
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        InMemorySdk::boot(self::environment($parameters));

        $facade->registerSubscribers(...self::subscribers($parameters));
    }

    /**
     * @return list<Subscriber>
     */
    public static function subscribers(ParameterCollection $parameters): array
    {
        if (!self::resetsStorage($parameters)) {
            return [];
        }

        return [
            new ResetStorageBeforeFirstTest(),
            new ResetStorageAfterTest(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function environment(ParameterCollection $parameters): array
    {
        $environment = [];
        foreach (array_keys(InMemorySdk::ENVIRONMENT) as $variable) {
            if ($parameters->has($variable)) {
                $environment[$variable] = $parameters->get($variable);
            }
        }

        return $environment;
    }

    public static function resetsStorage(ParameterCollection $parameters): bool
    {
        if (!$parameters->has(self::RESET_STORAGE)) {
            return true;
        }
        $value = $parameters->get(self::RESET_STORAGE);

        return match (strtolower($value)) {
            'true' => true,
            'false' => false,
            default => throw new InvalidArgumentException(sprintf(
                'Parameter "%s" of %s must be "true" or "false", got "%s"',
                self::RESET_STORAGE,
                self::class,
                $value,
            )),
        };
    }
}
