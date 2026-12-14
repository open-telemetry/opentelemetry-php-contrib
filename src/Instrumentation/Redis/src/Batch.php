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
 *
 * A batch only keeps the commands its query text shows. To describe a batch that can be large,
 * without keeping every command of it, use a {@see BatchBuilder}.
 */
final class Batch implements Operation
{
    public const PIPELINE = 'PIPELINE';
    public const MULTI = 'MULTI';

    /**
     * How many commands the query text of a batch shows.
     */
    public const MAX_COMMANDS_IN_QUERY_TEXT = 16;

    /** @var list<Command> the commands the query text shows */
    private array $shown;
    private int $size;
    /** @var non-empty-string|null the command, when every command of the batch is the same one */
    private ?string $commandName;

    /**
     * @param string $type {@see self::PIPELINE} or {@see self::MULTI}
     * @param list<Command> $commands
     */
    public function __construct(
        private readonly string $type,
        array $commands,
    ) {
        $names = array_unique(array_map(static fn (Command $command): string => $command->name(), $commands));

        $this->shown = array_slice($commands, 0, self::MAX_COMMANDS_IN_QUERY_TEXT);
        $this->size = count($commands);
        $this->commandName = count($names) === 1 ? $names[array_key_first($names)] : null;
    }

    /**
     * A batch of which only the first commands were kept.
     *
     * @internal use a {@see BatchBuilder}
     *
     * @param list<Command> $first the first commands of the batch, at least as many as the query text shows
     * @param int $size how many commands the batch has
     * @param non-empty-string|null $commandName the command, when every command of the batch is the same one
     */
    public static function of(string $type, array $first, int $size, ?string $commandName): self
    {
        $batch = new self($type, $first);
        $batch->size = $size;
        $batch->commandName = $commandName;

        return $batch;
    }

    /**
     * The type followed by the command when every command is the same, such as `PIPELINE SET`, and
     * the type alone when they differ.
     */
    #[\Override]
    public function name(): string
    {
        if ($this->size === 1 && isset($this->shown[0])) {
            return $this->shown[0]->name();
        }

        return $this->commandName === null ? $this->type : $this->type . ' ' . $this->commandName;
    }

    #[\Override]
    public function queryText(): string
    {
        $text = implode('; ', array_map(static fn (Command $command): string => $command->queryText(), $this->shown));

        return $this->size > count($this->shown) ? $text . '; ...' : $text;
    }

    #[\Override]
    public function batchSize(): ?int
    {
        return $this->size === 1 ? null : $this->size;
    }

    #[\Override]
    public function storedProcedureName(): ?string
    {
        return $this->size === 1 && isset($this->shown[0]) ? $this->shown[0]->storedProcedureName() : null;
    }
}
