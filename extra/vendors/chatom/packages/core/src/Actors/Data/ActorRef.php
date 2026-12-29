<?php

declare(strict_types=1);

namespace Chatom\Actors\Data;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Packman\Attributes\Api;
use Stringable;

#[Api(since: '1.0')]
final readonly class ActorRef implements Stringable
{
    /** The type of the built-in provider for the application's user model. */
    public const string USER = 'user';

    /** The shape of an actor type alias: a lowercase letter, then lowercase letters, digits, `_` or `-`, at most 32 bytes. */
    public const string TYPE_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/';

    private function __construct(public string $type, public string $id) {}

    public static function of(string $type, string|int $id): self
    {
        $id = (string) $id;

        if (preg_match(self::TYPE_PATTERN, $type) !== 1) {
            throw InvalidCommandException::field(self::class, 'type', 'must be a stable lowercase alias');
        }

        if ($id === '' || strlen($id) > 64) {
            throw InvalidCommandException::field(self::class, 'id', 'must be 1..64 bytes');
        }

        return new self(type: $type, id: $id);
    }

    public static function parse(string $ref): self
    {
        $separator = strpos($ref, ':');

        if ($separator === false) {
            throw InvalidCommandException::field(self::class, 'type', 'is missing');
        }

        return self::of(substr($ref, 0, $separator), substr($ref, $separator + 1));
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }

    public function __toString(): string
    {
        return $this->type.':'.$this->id;
    }
}
