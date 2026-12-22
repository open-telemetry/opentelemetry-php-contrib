<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\Redis;

use function count;

/**
 * Collects the commands of a pipeline or a transaction as the client queues them.
 *
 * A batch can hold any number of commands, and its span only shows the first of them. So only
 * those are kept and have their query text rendered. Of the others, the builder counts them and
 * notes their names, which is all the span needs.
 */
final class BatchBuilder
{
    /** @var list<Command> */
    private array $first = [];
    private int $size = 0;
    /** @var non-empty-string|null the name of the first command */
    private ?string $commandName = null;
    private bool $sameCommand = true;

    /**
     * @param string $name the command, in any case, such as `get` or `HSET`
     * @param array<array-key, mixed> $arguments the arguments as the client was given them
     */
    public function add(string $name, array $arguments = []): void
    {
        if (count($this->first) < Batch::MAX_COMMANDS_IN_QUERY_TEXT) {
            $command = new Command($name, $arguments);
            $this->first[] = $command;
            $name = $command->name();
        } else {
            $name = Command::nameOf($name);
        }

        $this->commandName ??= $name;
        $this->sameCommand = $this->sameCommand && $this->commandName === $name;
        $this->size++;
    }

    /**
     * How many commands were added.
     */
    public function size(): int
    {
        return $this->size;
    }

    /**
     * @param string $type {@see Batch::PIPELINE} or {@see Batch::MULTI}
     */
    public function build(string $type): Batch
    {
        return Batch::of($type, $this->first, $this->size, $this->sameCommand ? $this->commandName : null);
    }
}
