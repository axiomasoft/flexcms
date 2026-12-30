<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Scope;

use InvalidArgumentException;

/**
 * Product-neutral descriptor defining a scoped database column and its active value.
 */
final readonly class ScopeDescriptor
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    public function __construct(
        private string $type,
        private string $columnName,
        private ?string $storedValue,
        private bool $allowsNullableScope = false,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $this->type) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid scope type "%s".', $this->type));
        }

        if (preg_match(self::IDENTIFIER_PATTERN, $this->columnName) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid scope column name "%s".', $this->columnName));
        }

        if ($this->storedValue !== null) {
            if ($this->storedValue === '' || preg_match('/[\x00-\x1f\x7f]/', $this->storedValue) === 1) {
                throw new InvalidArgumentException('Scope stored value must be non-empty and free of control characters.');
            }
        } elseif (! $this->allowsNullableScope) {
            throw new InvalidArgumentException(sprintf(
                'Non-nullable scope "%s" (%s) requires a non-null stored value.',
                $this->type,
                $this->columnName,
            ));
        }
    }

    public static function required(string $type, string $columnName, string $storedValue): self
    {
        return new self($type, $columnName, $storedValue, false);
    }

    public static function nullable(string $type, string $columnName, ?string $storedValue = null): self
    {
        return new self($type, $columnName, $storedValue, true);
    }

    public function type(): string
    {
        return $this->type;
    }

    public function columnName(): string
    {
        return $this->columnName;
    }

    public function storedValue(): ?string
    {
        return $this->storedValue;
    }

    public function allowsNullableScope(): bool
    {
        return $this->allowsNullableScope;
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type
            && $this->columnName === $other->columnName
            && $this->storedValue === $other->storedValue
            && $this->allowsNullableScope === $other->allowsNullableScope;
    }
}
