<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function array_is_list;
use function array_key_first;
use function count;
use function in_array;
use function is_array;
use function is_scalar;
use function mb_strcut;
use function strlen;
use function strtoupper;
use function trim;

/**
 * One Redis command.
 *
 * The arguments are read once, to build the query text, and are not kept: a command queued in a
 * pipeline should not hold its values until the pipeline runs.
 */
final class Command implements Operation
{
    /**
     * Commands whose first argument is not a key: it is a secret, a message, or a script that can
     * have values written into it.
     */
    private const REDACT_EVERY_ARGUMENT = [
        'ACL', 'AUTH', 'CONFIG', 'ECHO', 'EVAL', 'EVAL_RO', 'HELLO', 'MIGRATE', 'PING',
    ];

    /**
     * Commands whose first argument names the Lua script or function they run.
     */
    private const RUNS_STORED_PROCEDURE = ['EVALSHA', 'EVALSHA_RO', 'FCALL', 'FCALL_RO'];

    /**
     * Commands that phpredis and Relay take as one array of keys and values. Its keys are the keys
     * Redis is sent, also when PHP sees the array as a list: `mSet(['a', 'b'])` sets the keys `0` and `1`.
     */
    private const TAKES_KEYS_AND_VALUES = ['MSET', 'MSETNX'];

    private const MAX_ARGUMENT_LENGTH = 128;
    private const MAX_ARGUMENTS = 16;

    /** @var non-empty-string */
    private readonly string $name;
    private readonly string $queryText;
    private readonly ?string $storedProcedureName;

    /**
     * @param string $name the command, in any case, such as `get` or `HSET`
     * @param array<array-key, mixed> $arguments the arguments as the client was given them
     */
    public function __construct(string $name, array $arguments = [])
    {
        $this->name = self::nameOf($name);

        $first = $arguments === [] ? null : $arguments[array_key_first($arguments)];
        $this->storedProcedureName = in_array($this->name, self::RUNS_STORED_PROCEDURE, true) && is_scalar($first)
            ? (string) $first
            : null;
        $this->queryText = $this->render($arguments);
    }

    /**
     * The name a command is reported under: in upper case, and `UNKNOWN` when the client gave none.
     *
     * @return non-empty-string
     */
    public static function nameOf(string $name): string
    {
        $name = strtoupper(trim($name));

        return $name === '' ? 'UNKNOWN' : $name;
    }

    #[\Override]
    public function name(): string
    {
        return $this->name;
    }

    #[\Override]
    public function queryText(): string
    {
        return $this->queryText;
    }

    #[\Override]
    public function batchSize(): ?int
    {
        return null;
    }

    #[\Override]
    public function storedProcedureName(): ?string
    {
        return $this->storedProcedureName;
    }

    /**
     * Keeps the first argument, which for most commands is the key, and replaces every other one
     * with `?`. Which of the later arguments are values depends on the command, so none are kept.
     *
     * phpredis and Relay take the keys, fields and values of some commands as an array, such as
     * `mSet(['k1' => 'v1'])`. An array is read as the arguments it is sent as, so the command reads
     * the same whichever client sent it: `MSET k1 ?`.
     *
     * The conventions ask that query text is only collected when every literal value is replaced,
     * and that its size is limited.
     *
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/database-spans.md#sanitization-of-dbquerytext
     *
     * @param array<array-key, mixed> $arguments
     */
    private function render(array $arguments): string
    {
        $text = $this->name;
        $position = 0;
        $first = $arguments === [] ? null : $arguments[array_key_first($arguments)];
        $flattened = count($arguments) === 1 && is_array($first) && in_array($this->name, self::TAKES_KEYS_AND_VALUES, true)
            ? self::flatten($first, true)
            : self::flatten($arguments);
        foreach ($flattened as $argument) {
            if ($position === self::MAX_ARGUMENTS) {
                $text .= ' ...';

                break;
            }

            $keep = $position === 0
                && is_scalar($argument)
                && !in_array($this->name, self::REDACT_EVERY_ARGUMENT, true);
            $text .= ' ' . ($keep ? self::truncate((string) $argument) : '?');
            $position++;
        }

        return $text;
    }

    /**
     * The arguments in the order Redis is sent them: an array argument gives its elements, each
     * after its key when the array is not a list. Lazy, as only the first arguments are rendered.
     *
     * An array within an array argument is one value, and is not read: a value can be an array
     * that contains itself, which has no end.
     *
     * @param array<array-key, mixed> $arguments
     * @param bool $withKeys whether each element is sent after its key
     * @param bool $flattenArrays whether an element that is an array gives its own elements
     * @return iterable<mixed>
     */
    private static function flatten(array $arguments, bool $withKeys = false, bool $flattenArrays = true): iterable
    {
        /** @psalm-suppress MixedAssignment */
        foreach ($arguments as $key => $argument) {
            if ($withKeys) {
                yield $key;
            }
            if ($flattenArrays && is_array($argument)) {
                yield from self::flatten($argument, !array_is_list($argument), false);
            } else {
                yield $argument;
            }
        }
    }

    private static function truncate(string $argument): string
    {
        return strlen($argument) > self::MAX_ARGUMENT_LENGTH
            ? mb_strcut($argument, 0, self::MAX_ARGUMENT_LENGTH) . '...'
            : $argument;
    }
}
