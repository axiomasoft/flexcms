<?php

declare(strict_types=1);

namespace Flex\Sdk\Entity;

use InvalidArgumentException;

/** Canonical two-part identity of a registered entity type. */
final readonly class EntityTypeKey
{
    public const string PATTERN = '/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$/D';

    private string $domain;

    private string $entity;

    private function __construct(public string $value)
    {
        [$this->domain, $this->entity] = explode('.', $value, 2);
    }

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
        return $this->domain;
    }

    #[\NoDiscard]
    public function entity(): string
    {
        return $this->entity;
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
