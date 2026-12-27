<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\MongoDB;

/**
 * The writes a server rejected in the reply of a command that otherwise succeeded.
 *
 * @internal
 */
final class MongoDBWriteErrors
{
    /**
     * The commands whose reply can carry write errors. Only their replies are read: reading a reply
     * deserializes it, which for a read command means every document in the batch.
     */
    public const COMMANDS = ['insert', 'update', 'delete', 'findAndModify'];

    private function __construct(
        public readonly string $description,
        public readonly ?string $code,
    ) {
    }

    /**
     * The description and code leave out the server's message, as for a duplicate key it contains the key's value.
     */
    public static function fromReply(object $reply): ?self
    {
        /** @var mixed $writeErrors */
        $writeErrors = $reply->writeErrors ?? null;
        if (is_array($writeErrors) && $writeErrors !== []) {
            $count = count($writeErrors);

            return new self(
                $count === 1 ? '1 write error' : $count . ' write errors',
                self::code($writeErrors[array_key_first($writeErrors)]),
            );
        }

        /** @var mixed $writeConcernError */
        $writeConcernError = $reply->writeConcernError ?? null;
        if ($writeConcernError !== null) {
            return new self('Write concern error', self::code($writeConcernError));
        }

        return null;
    }

    private static function code(mixed $error): ?string
    {
        /** @var mixed $code */
        $code = is_object($error) ? $error->code ?? null : null;

        return is_int($code) ? (string) $code : null;
    }
}
