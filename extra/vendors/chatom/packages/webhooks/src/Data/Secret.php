<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Data;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Packman\Attributes\Api;
use SensitiveParameter;
use SensitiveParameterValue;
use Stringable;

/** An opaque signing key. Plaintext is deliberately absent from its properties.
 */
#[Api(since: '1.0')]
final readonly class Secret implements JsonSerializable, Stringable
{
    private function __construct(private SensitiveParameterValue $value, private int $keyVersion) {}

    public static function fromString(#[SensitiveParameter] string $value, int $version): self
    {
        if (preg_match('/^whsec_[A-Za-z0-9+\/]+={0,2}$/D', $value) !== 1) {
            throw new InvalidArgumentException('secret_format');
        }

        $decoded = base64_decode(substr($value, 6), true);

        if ($decoded === false || strlen($decoded) < 24 || strlen($decoded) > 64) {
            throw new InvalidArgumentException('secret_format');
        }

        return new self(new SensitiveParameterValue($value), $version);
    }

    public function reveal(): string
    {
        $value = $this->value->getValue();

        if (! is_string($value)) {
            throw new LogicException('secret_format');
        }

        return $value;
    }

    public function version(): int
    {
        return $this->keyVersion;
    }

    public function equals(#[SensitiveParameter] self $other): bool
    {
        return hash_equals($this->reveal(), $other->reveal());
    }

    public function __toString(): string
    {
        return '[redacted]';
    }

    public function jsonSerialize(): string
    {
        return '[redacted]';
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new LogicException('secret_serialization_forbidden');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('secret_serialization_forbidden');
    }

    /** @param array<string, mixed> $properties */
    public static function __set_state(#[SensitiveParameter] array $properties): self
    {
        throw new LogicException('secret_serialization_forbidden');
    }
}
