<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Contrib\Instrumentation\Redis\Unit;

use OpenTelemetry\Contrib\Instrumentation\Redis\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandTest extends TestCase
{
    #[DataProvider('queryTexts')]
    public function test_query_text_keeps_the_key_and_redacts_the_rest(string $name, array $arguments, string $expected): void
    {
        $this->assertSame($expected, (new Command($name, $arguments))->queryText());
    }

    public static function queryTexts(): iterable
    {
        yield 'no arguments' => ['ping', [], 'PING'];
        yield 'a key' => ['get', ['user:1'], 'GET user:1'];
        yield 'a key and a value' => ['SET', ['user:1', 'secret'], 'SET user:1 ?'];
        yield 'a key, fields and values' => ['hmset', ['hash', 'field', 'value', 'other', 'value'], 'HMSET hash ? ? ? ?'];
        yield 'an array in place of the key' => ['mset', [['a' => 'secret', 'b' => 'secret']], 'MSET ?'];
        yield 'options after the value' => ['set', ['key', 'value', ['EX' => 60]], 'SET key ? ?'];
        yield 'a numeric key' => ['get', [42], 'GET 42'];
        yield 'a password' => ['auth', ['hunter2'], 'AUTH ?'];
        yield 'a user and a password' => ['AUTH', ['admin', 'hunter2'], 'AUTH ? ?'];
        yield 'a handshake that authenticates' => ['hello', [3, 'AUTH', 'admin', 'hunter2'], 'HELLO ? ? ? ?'];
        yield 'a message' => ['ping', ['a secret'], 'PING ?'];
        yield 'a script, which can have values written into it' => ['eval', ["return redis.call('set', 'k', 'secret')", 0], 'EVAL ? ?'];
        yield 'a setting' => ['config', ['SET', 'requirepass', 'hunter2'], 'CONFIG ? ? ?'];
        yield 'a channel and a message' => ['publish', ['news', 'a secret'], 'PUBLISH news ?'];
        yield 'keys and values in turn' => ['mset', ['a', 'secret', 'b', 'secret'], 'MSET a ? ? ?'];
    }

    public function test_name_is_upper_case(): void
    {
        $this->assertSame('HGETALL', (new Command(' hGetAll '))->name());
    }

    public function test_a_command_without_a_name_is_unknown(): void
    {
        $this->assertSame('UNKNOWN', (new Command(''))->name());
    }

    public function test_a_long_key_is_cut(): void
    {
        $text = (new Command('get', [str_repeat('k', 500)]))->queryText();

        $this->assertSame('GET ' . str_repeat('k', 128) . '...', $text);
    }

    public function test_many_arguments_are_cut(): void
    {
        $text = (new Command('del', array_fill(0, 100, 'key')))->queryText();

        $this->assertSame('DEL key' . str_repeat(' ?', 15) . ' ...', $text);
    }

    #[DataProvider('storedProcedures')]
    public function test_stored_procedure_name(string $name, array $arguments, ?string $expected): void
    {
        $this->assertSame($expected, (new Command($name, $arguments))->storedProcedureName());
    }

    public static function storedProcedures(): iterable
    {
        yield 'a script by its digest' => ['evalsha', ['e0e1f9fabfc9d4800c877a703b823ac0578ff8db', ['key'], 1], 'e0e1f9fabfc9d4800c877a703b823ac0578ff8db'];
        yield 'a function' => ['fcall', ['getCustomer', ['key']], 'getCustomer'];
        yield 'a script sent with the command' => ['eval', ['return 1'], null];
        yield 'another command' => ['get', ['key'], null];
    }

    public function test_a_command_is_not_a_batch(): void
    {
        $this->assertNull((new Command('get', ['key']))->batchSize());
    }
}
