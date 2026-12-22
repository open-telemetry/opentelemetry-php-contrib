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
        yield 'keys and values as an array' => ['mset', [['a' => 'secret', 'b' => 'secret']], 'MSET a ? ? ?'];
        yield 'fields and values as an array' => ['hmset', ['hash', ['field' => 'value', 'other' => 'value']], 'HMSET hash ? ? ? ?'];
        yield 'keys as an array' => ['del', [['a', 'b']], 'DEL a ?'];
        yield 'members as an array' => ['sAddArray', ['set', ['secret', 'secret']], 'SADDARRAY set ? ?'];
        yield 'an array within an array' => ['xadd', ['stream', '*', ['field' => ['secret']]], 'XADD stream ? ? ?'];
        yield 'an empty array' => ['del', [[]], 'DEL'];
        yield 'keys and values as a list' => ['mset', [['secret', 'secret']], 'MSET 0 ? ? ?'];
        yield 'keys and values as a list, if not set' => ['msetnx', [['secret', 'secret']], 'MSETNX 0 ? ? ?'];
        yield 'arrays within an array within an array' => ['xadd', ['stream', '*', ['field' => ['secret', ['secret']]]], 'XADD stream ? ? ?'];
        yield 'a numeric key of an array' => ['mset', [[7 => 'secret', 8 => 'secret']], 'MSET 7 ? ? ?'];
        yield 'options after the value' => ['set', ['key', 'value', ['EX' => 60]], 'SET key ? ? ?'];
        yield 'a password as an array' => ['auth', [['admin', 'hunter2']], 'AUTH ? ?'];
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

    public function test_a_long_key_is_cut_between_characters(): void
    {
        // The 128th byte is the first of the two bytes of "é".
        $text = (new Command('get', [str_repeat('k', 127) . str_repeat('é', 10)]))->queryText();

        $this->assertSame('GET ' . str_repeat('k', 127) . '...', $text);
    }

    public function test_a_long_key_that_ends_on_a_character_is_cut_there(): void
    {
        $text = (new Command('get', [str_repeat('é', 100)]))->queryText();

        $this->assertSame('GET ' . str_repeat('é', 64) . '...', $text);
    }

    public function test_a_key_that_is_not_utf8_is_not_shown(): void
    {
        $this->assertSame('SET ? ?', (new Command('set', [md5('x', true), 'value']))->queryText());
        $this->assertSame('GET ?', (new Command('get', [str_repeat("\xFF", 500)]))->queryText());
        $this->assertSame('GET ?', (new Command('get', [str_repeat('k', 100) . "\xFF" . str_repeat('k', 100)]))->queryText());
    }

    public function test_a_stored_procedure_name_that_is_not_utf8_is_not_reported(): void
    {
        $command = new Command('fcall', ["\xFF\xFE", 0]);

        $this->assertNull($command->storedProcedureName());
        $this->assertSame('FCALL ? ?', $command->queryText());
    }

    public function test_many_arguments_are_cut(): void
    {
        $text = (new Command('del', array_fill(0, 100, 'key')))->queryText();

        $this->assertSame('DEL key' . str_repeat(' ?', 15) . ' ...', $text);
    }

    public function test_a_value_that_contains_itself_is_one_argument(): void
    {
        // phpredis stores such a value with a PHP serializer.
        $value = [];
        $value[] = &$value;

        $this->assertSame('SET key ?', (new Command('set', ['key', $value]))->queryText());
        $this->assertSame('MSET key ?', (new Command('mset', [['key' => $value]]))->queryText());
    }

    public function test_a_large_array_argument_is_cut(): void
    {
        $text = (new Command('mset', [array_fill_keys(range(1, 50000), 'secret')]))->queryText();

        $this->assertSame('MSET 1' . str_repeat(' ?', 15) . ' ...', $text);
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
