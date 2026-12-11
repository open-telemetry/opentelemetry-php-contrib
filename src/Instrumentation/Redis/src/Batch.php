<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function array_map;
use function array_slice;
use function array_unique;
use function count;
use function implode;

/**
 * Commands sent together: a pipeline, or a `MULTI` transaction.
 *
 * A batch of one command is reported as that command, as the conventions ask.
 */
final class Batch implements Operation
{
    public const PIPELINE = 'PIPELINE';
    public const MULTI = 'MULTI';

    private const MAX_COMMANDS_IN_QUERY_TEXT = 16;

    /**
     * @param string $type {@see self::PIPELINE} or {@see self::MULTI}
     * @param list<Command> $commands
     */
    public function __construct(
        private readonly string $type,
        private readonly array $commands,
    ) {
    }

    /**
     * The type followed by the command when every command is the same, such as `PIPELINE SET`, and
     * the type alone when they differ.
     */
    #[\Override]
    public function name(): string
    {
        if (count($this->commands) === 1) {
            return $this->commands[0]->name();
        }

        $names = array_unique(array_map(static fn (Command $command): string => $command->name(), $this->commands));

        return count($names) === 1 ? $this->type . ' ' . $names[array_key_first($names)] : $this->type;
    }

    #[\Override]
    public function queryText(): string
    {
        $shown = array_slice($this->commands, 0, self::MAX_COMMANDS_IN_QUERY_TEXT);
        $text = implode('; ', array_map(static fn (Command $command): string => $command->queryText(), $shown));

        return count($this->commands) > count($shown) ? $text . '; ...' : $text;
    }

    #[\Override]
    public function batchSize(): ?int
    {
        return count($this->commands) === 1 ? null : count($this->commands);
    }

    #[\Override]
    public function storedProcedureName(): ?string
    {
        return count($this->commands) === 1 ? $this->commands[0]->storedProcedureName() : null;
    }
}
