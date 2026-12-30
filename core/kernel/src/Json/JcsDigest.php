<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Json;

use InvalidArgumentException;

final readonly class JcsDigest
{
    public const string PREFIX = 'jcs-sha256-v1:';

    public function __construct(public string $value)
    {
        if (preg_match('/\Ajcs-sha256-v1:[0-9a-f]{64}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid JCS content digest.');
        }
    }

    public static function ofCanonical(string $canonicalJson): self
    {
        return new self(self::PREFIX.hash('sha256', $canonicalJson));
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }
}
