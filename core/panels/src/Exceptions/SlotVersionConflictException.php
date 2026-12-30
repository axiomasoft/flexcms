<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Exceptions;

use RuntimeException;

final class SlotVersionConflictException extends RuntimeException
{
    public const int HTTP_STATUS = 409;

    public const string ERROR_CODE = 'version_conflict';

    public function __construct(
        public readonly string $source,
        public readonly int $expectedVersion,
        public readonly ?int $actualVersion,
        ?string $message = null,
    ) {
        $resolvedMessage = $message ?? sprintf(
            'Version conflict in %s: expected version %d, found %s.',
            $source,
            $expectedVersion,
            $actualVersion === null ? 'missing' : (string) $actualVersion,
        );

        parent::__construct($resolvedMessage, self::HTTP_STATUS);
    }

    public static function forHost(int $expected, ?int $actual): self
    {
        return new self('host', $expected, $actual);
    }

    public static function forSlot(string $slotId, int $expected, ?int $actual): self
    {
        return new self('slot:'.$slotId, $expected, $actual);
    }
}
