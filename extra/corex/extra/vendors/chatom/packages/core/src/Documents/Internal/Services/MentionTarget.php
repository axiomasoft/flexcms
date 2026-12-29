<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Packman\Attributes\Internal;

/**
 * The actor a `mention` node names by its `actorType` and `actorId` attrs. Every reader (the validator, the plain-text
 * renderer, the structured mention extractor) resolves the target through here.
 */
#[Internal]
final class MentionTarget
{
    /**
     * The mentioned actor, or null when the node does not name one usable: no id, an id that is not 1..64 bytes, or an
     * `actorId` without a valid `actorType`.
     *
     * @param  array<string, mixed>  $attrs
     */
    public static function of(array $attrs): ?ActorRef
    {
        $id = self::scalar($attrs['actorId'] ?? null);
        $type = $attrs['actorType'] ?? null;

        if ($id === null || ! is_string($type)) {
            return null;
        }

        try {
            return ActorRef::of($type, $id);
        } catch (InvalidCommandException) {
            return null;
        }
    }

    /**
     * Whether the node names an `actorId` at all, however unusable the target is.
     *
     * @param  array<string, mixed>  $attrs
     */
    public static function names(array $attrs): bool
    {
        return self::scalar($attrs['actorId'] ?? null) !== null;
    }

    private static function scalar(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
