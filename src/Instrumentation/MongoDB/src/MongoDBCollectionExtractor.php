<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\MongoDB;

final class MongoDBCollectionExtractor
{
    public static function extract(object $command): ?string
    {
        $fields = (array) $command;

        // explain wraps the command it explains, which names the collection.
        if (array_key_first($fields) === 'explain' && is_object($fields['explain'])) {
            return self::extract($fields['explain']);
        }

        // getMore names the cursor ID first and the collection in its own field.
        /** @var mixed $maybeCollectionName */
        $maybeCollectionName = array_key_first($fields) === 'getMore'
            ? $fields['collection'] ?? null
            : array_values($fields)[0] ?? null;

        return is_string($maybeCollectionName) ? $maybeCollectionName : null;
    }
}
