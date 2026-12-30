<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

use InvalidArgumentException;
use SensitiveParameter;

final readonly class WireKey
{
    public const string ID = '[A-Za-z0-9._:-]{1,64}';

    public function __construct(public string $id, #[SensitiveParameter] private string $secret)
    {
        if (preg_match('/\A'.self::ID.'\z/', $id) !== 1 || strlen($secret) < 32) {
            throw new InvalidArgumentException('Invalid Wire HMAC key.');
        }
    }

    public function mac(string $signingString): string
    {
        return hash_hmac('sha256', $signingString, $this->secret);
    }

    /** @return array{id: string} */
    public function __debugInfo(): array
    {
        return ['id' => $this->id];
    }
}
