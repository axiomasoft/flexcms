<?php

declare(strict_types=1);

namespace Flex\Runtime\Wire;

use Flex\Runtime\FileSecrets;
use Flex\Wire\Signing\KeyRingInterface;
use Flex\Wire\Signing\WireKey;
use RuntimeException;

final readonly class MountedWireKeys implements KeyRingInterface
{
    public function __construct(private FileSecrets $files) {}

    public function signingKey(string $issuerCell): WireKey
    {
        ['kid' => $kid, 'key' => $key] = $this->files->key($issuerCell.'.json', 32);

        return new WireKey($kid, $key);
    }

    public function verificationKey(string $issuerCell, string $kid): ?WireKey
    {
        $ring = $this->files->keyring($issuerCell.'.json');
        if (preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $kid) !== 1 || ! array_key_exists($kid, $ring->keys)) {
            return null;
        }
        $key = $ring->key($kid, 32);
        if ($key === null) {
            throw new RuntimeException('Invalid wire verification key material.');
        }

        return new WireKey($kid, $key);
    }
}
