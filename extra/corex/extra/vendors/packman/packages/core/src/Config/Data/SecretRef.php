<?php

declare(strict_types=1);

namespace Packman\Config\Data;

use JsonSerializable;
use LogicException;
use Packman\Attributes\Api;
use SensitiveParameter;
use Stringable;
use WeakMap;

#[Api(since: '1.0')]
final readonly class SecretRef implements JsonSerializable, Stringable
{
    public function __construct(
        #[SensitiveParameter]
        string $value,
    ) {
        self::store()[$this] = $value;
    }

    public function reveal(): string
    {
        return self::store()[$this] ?? '';
    }

    public function isPresent(): bool
    {
        return $this->reveal() !== '';
    }

    public function __toString(): string
    {
        return '[redacted]';
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    public function jsonSerialize(): string
    {
        return '[redacted]';
    }

    /** @return array<string, string> */
    public function __serialize(): array
    {
        throw new LogicException('SecretRef must not be serialized.');
    }

    /** @return WeakMap<self, string> */
    private static function store(): WeakMap
    {
        /** @var WeakMap<self, string>|null $values */
        static $values = null;

        if (! $values instanceof WeakMap) {
            /** @var WeakMap<self, string> $map */
            $map = new WeakMap;
            $values = $map;
        }

        return $values;
    }
}
