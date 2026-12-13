<?php

declare(strict_types=1);

namespace OpenTelemetry\TestUtils\Tests\Unit\PHPUnit;

use InvalidArgumentException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Common\Export\InMemoryStorageManager;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\TestUtils\InMemorySdk;
use OpenTelemetry\TestUtils\PHPUnit\Extension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\ParameterCollection;

/**
 * The extension is registered in this package's phpunit.xml.dist, so these tests run under it.
 */
class ExtensionTest extends TestCase
{
    /**
     * Writes to the storage directly: PHPUnit 10 calls data providers before it loads the
     * extension, so the SDK is not yet set up here.
     */
    public static function exportingProvider(): array
    {
        InMemoryStorageManager::spans()->append('from-data-provider');

        return [['from-data-provider']];
    }

    #[DataProvider('exportingProvider')]
    public function test_storage_is_empty_before_the_first_test(string $exported): void
    {
        $this->assertNotContains($exported, InMemoryStorageManager::spans()->getArrayCopy());
        $this->assertCount(0, InMemoryStorageManager::spans());
    }

    public function test_sdk_exports_to_memory(): void
    {
        Globals::tracerProvider()->getTracer('test')->spanBuilder('one')->startSpan()->end();
        Globals::loggerProvider()->getLogger('test')->emit(new \OpenTelemetry\API\Logs\LogRecord('one'));

        $spans = InMemoryStorageManager::spans();
        $this->assertCount(1, $spans);
        $this->assertInstanceOf(ImmutableSpan::class, $spans[0]);
        $this->assertSame('one', $spans[0]->getName());
        $this->assertCount(1, InMemoryStorageManager::logs());
    }

    #[Depends('test_sdk_exports_to_memory')]
    public function test_storage_is_reset_after_each_test(): void
    {
        $this->assertCount(0, InMemoryStorageManager::spans());
        $this->assertCount(0, InMemoryStorageManager::logs());
    }

    public function test_reset_empties_every_storage(): void
    {
        InMemoryStorageManager::spans()->append('span');
        InMemoryStorageManager::metrics()->append('metric');
        InMemoryStorageManager::logs()->append('log');

        InMemorySdk::reset();

        $this->assertCount(0, InMemoryStorageManager::spans());
        $this->assertCount(0, InMemoryStorageManager::metrics());
        $this->assertCount(0, InMemoryStorageManager::logs());
    }

    public function test_environment_is_set_for_the_sdk(): void
    {
        foreach (InMemorySdk::ENVIRONMENT as $variable => $value) {
            $this->assertSame($value, getenv($variable), $variable);
            $this->assertSame($value, $_SERVER[$variable] ?? null, $variable);
        }
    }

    public function test_environment_parameters_replace_defaults(): void
    {
        $parameters = ParameterCollection::fromArray([
            'OTEL_PHP_TRACES_PROCESSOR' => 'batch',
            'OTEL_SERVICE_NAME' => 'ignored',
            Extension::RESET_STORAGE => 'false',
        ]);

        $this->assertSame(['OTEL_PHP_TRACES_PROCESSOR' => 'batch'], Extension::environment($parameters));
    }

    public function test_storage_is_reset_by_default(): void
    {
        $this->assertTrue(Extension::resetsStorage(ParameterCollection::fromArray([])));
    }

    #[DataProvider('resetStorageProvider')]
    public function test_reset_storage_parameter(string $value, bool $expected): void
    {
        $parameters = ParameterCollection::fromArray([Extension::RESET_STORAGE => $value]);

        $this->assertSame($expected, Extension::resetsStorage($parameters));
    }

    public static function resetStorageProvider(): array
    {
        return [
            ['true', true],
            ['TRUE', true],
            ['false', false],
            ['False', false],
        ];
    }

    public function test_reset_storage_parameter_rejects_other_values(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Extension::resetsStorage(ParameterCollection::fromArray([Extension::RESET_STORAGE => 'no']));
    }
}
