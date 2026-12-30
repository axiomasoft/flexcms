<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Entity;

use InvalidArgumentException;

/**
 * Universal two-segment entity type key `<domain>.<entity>` (SDK contract).
 *
 * Covers core entities (`sales.deal`), runtime smart processes (`sp.<slug>`, zero DDL) and native
 * verticals (`vert_<slug>.<entity>`). Replaces every hardcoded entity list across cells.
 * Pure value object: validation only, zero I/O.
 */
final readonly class EntityTypeKey
{
    public const string PATTERN = '/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$/D';

    private const string SMART_PROCESS_DOMAIN = 'sp';

    private function __construct(public string $value) {}

    /**
     * @throws InvalidArgumentException when the value is not a lowercase `<domain>.<entity>` key
     */
    #[\NoDiscard]
    public static function fromString(string $value): self
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityTypeKey "%s" must match lowercase snake_case <domain>.<entity>.',
                $value,
            ));
        }

        return new self($value);
    }

    #[\NoDiscard]
    public function domain(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    #[\NoDiscard]
    public function entity(): string
    {
        return explode('.', $this->value, 2)[1] ?? '';
    }

    #[\NoDiscard]
    public function isSmartProcess(): bool
    {
        return $this->domain() === self::SMART_PROCESS_DOMAIN;
    }

    #[\NoDiscard]
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    #[\NoDiscard]
    public function toString(): string
    {
        return $this->value;
    }
}
