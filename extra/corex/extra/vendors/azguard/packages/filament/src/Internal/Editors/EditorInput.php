<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Editors;

use AzGuard\Kernel\Identity\ActorRef;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Shared scalar normalization and parsing helpers for Filament grant editors and filters.
 *
 * @internal
 */
#[Internal]
final class EditorInput
{
    public static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /**
     * Parses a non-empty timestamp string into a DateTimeImmutable.
     *
     * @throws InvalidArgumentException when the value is not a valid date/time string
     */
    public static function moment(mixed $value): ?DateTimeImmutable
    {
        $text = self::text($value);

        if ($text === null) {
            return null;
        }

        try {
            return new DateTimeImmutable($text);
        } catch (Throwable) {
            throw new InvalidArgumentException('not a moment');
        }
    }

    /**
     * Parses a form timestamp value, throwing a Filament ValidationException on failure.
     *
     * @throws ValidationException
     */
    public static function momentForField(mixed $value, string $field, string $message): ?DateTimeImmutable
    {
        try {
            return self::moment($value);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /**
     * Parses a filter actor value (`system` or `<type>:<id>`) into an ActorRef.
     *
     * @throws InvalidArgumentException when the actor format is invalid
     */
    public static function actor(?string $value): ?ActorRef
    {
        if ($value === null) {
            return null;
        }

        if ($value === 'system') {
            return ActorRef::system();
        }
        $parts = explode(':', $value, 2);

        if (count($parts) !== 2) {
            throw new InvalidArgumentException('unknown actor');
        }

        return ActorRef::of($parts[0], $parts[1]);
    }
}
