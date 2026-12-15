<?php

declare(strict_types=1);

namespace OpenTelemetry\TestUtils\Tests\Unit\PHPUnit;

use InvalidArgumentException;
use LogicException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Common\Export\InMemoryStorageManager;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\TestUtils\InMemorySdk;
use OpenTelemetry\TestUtils\PHPUnit\Extension;
use OpenTelemetry\TestUtils\PHPUnit\ResetStorageAfterTest;
use OpenTelemetry\TestUtils\PHPUnit\ResetStorageBeforeFirstTest;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Registry;
use ReflectionClass;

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

    /**
     * PHPUnit does not load extensions in the process of an isolated test, so boot() does its work
     * here. The process inherits the OTEL_* variables of this one, though, and the SDK loads itself
     * from them: {@see self::test_boot_loads_the_sdk()} shows that boot() loads it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_boot_sets_the_environment_once(): void
    {
        InMemorySdk::boot(['OTEL_PHP_LOGS_PROCESSOR' => 'batch']);
        // The same values again, or none, change nothing.
        InMemorySdk::boot(['OTEL_PHP_LOGS_PROCESSOR' => 'batch']);
        InMemorySdk::boot();

        $expected = ['OTEL_PHP_LOGS_PROCESSOR' => 'batch'] + InMemorySdk::ENVIRONMENT;
        foreach ($expected as $variable => $value) {
            $this->assertSame($value, getenv($variable), $variable);
            $this->assertSame($value, $_SERVER[$variable] ?? null, $variable);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_boot_refuses_other_values_once_the_sdk_is_loaded(): void
    {
        InMemorySdk::boot();

        try {
            InMemorySdk::boot(['OTEL_PHP_TRACES_PROCESSOR' => 'batch']);
            $this->fail('boot() should have thrown');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('already loaded with OTEL_PHP_TRACES_PROCESSOR=simple', $exception->getMessage());
            $this->assertStringContainsString('OTEL_PHP_TRACES_PROCESSOR=batch', $exception->getMessage());
        }
        $this->assertSame('simple', getenv('OTEL_PHP_TRACES_PROCESSOR'));
    }

    /**
     * In a process with no OTEL_* variable, where the SDK does not load itself.
     */
    public function test_boot_loads_the_sdk(): void
    {
        $this->assertSame('0', $this->exportASpan());
        $this->assertSame('1', $this->exportASpan('boot'));
    }

    private function exportASpan(string ...$arguments): string
    {
        $environment = array_filter(
            getenv(),
            static fn (string $variable): bool => !str_starts_with($variable, 'OTEL_'),
            ARRAY_FILTER_USE_KEY,
        );
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/export-a-span.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), (string) $errors);

        return (string) $output;
    }

    public function test_subscribers_reset_storage(): void
    {
        $subscribers = Extension::subscribers(ParameterCollection::fromArray([]));

        $this->assertCount(2, $subscribers);
        $this->assertInstanceOf(ResetStorageBeforeFirstTest::class, $subscribers[0]);
        $this->assertInstanceOf(ResetStorageAfterTest::class, $subscribers[1]);

        InMemoryStorageManager::spans()->append('span');
        (new ResetStorageBeforeFirstTest())->notify((new ReflectionClass(ExecutionStarted::class))->newInstanceWithoutConstructor());
        $this->assertCount(0, InMemoryStorageManager::spans());

        InMemoryStorageManager::spans()->append('span');
        (new ResetStorageAfterTest())->notify((new ReflectionClass(Finished::class))->newInstanceWithoutConstructor());
        $this->assertCount(0, InMemoryStorageManager::spans());
    }

    public function test_no_subscribers_when_storage_is_kept(): void
    {
        $parameters = ParameterCollection::fromArray([Extension::RESET_STORAGE => 'false']);

        $this->assertSame([], Extension::subscribers($parameters));
    }

    /**
     * PHPUnit accepts no subscribers once the tests run, so this only covers an extension that
     * registers none. The other tests of this class cover the one PHPUnit loaded.
     *
     * @psalm-suppress InternalClass,InternalMethod The running configuration has no public accessor
     */
    public function test_bootstrap_without_subscribers(): void
    {
        $this->expectNotToPerformAssertions();

        (new Extension())->bootstrap(
            Registry::get(),
            new Facade(),
            ParameterCollection::fromArray([Extension::RESET_STORAGE => 'false']),
        );
    }
}
