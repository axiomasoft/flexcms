<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Wire;

use FlexCMS\Runtime\FileSecrets;
use FlexCMS\Wire\Signing\KeyRingInterface;
use FlexCMS\Wire\Signing\WireKey;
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
        $ring = json_decode($this->files->read($issuerCell.'.json'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($ring) || ! is_array($ring['keys'] ?? null)) {
            throw new RuntimeException('Invalid wire verification keyring payload.');
        }
        if (preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $kid) !== 1 || ! array_key_exists($kid, $ring['keys'])) {
            return null;
        }
        $encoded = $ring['keys'][$kid];
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        if ($key === false || strlen($key) < 32) {
            throw new RuntimeException('Invalid wire verification key material.');
        }

        return new WireKey($kid, $key);
    }
}
