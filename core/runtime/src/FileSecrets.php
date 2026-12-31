<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Runtime\Data\KeyRing;
use InvalidArgumentException;
use RuntimeException;

final class FileSecrets
{
    /** @var array<string, array{identity: string, contents: string}> */
    private array $files = [];

    /** @var array<string, array{identity: string, ring: KeyRing}> */
    private array $keyrings = [];

    public function __construct(private readonly string $directory) {}

    public function read(string $name): string
    {
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}\z/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid secret filename.');
        }

        $path = $this->directory.'/'.$name;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            clearstatcache(true, $path);
            clearstatcache(true, $this->directory);
            $directory = @stat($this->directory);
            $file = @stat($path);
            if ($directory === false || $file === false || ($file['mode'] & 0170000) !== 0100000) {
                throw new RuntimeException('Secret mount or regular secret file is missing.');
            }

            $identity = $directory['dev'].':'.$directory['ino'].':'.$file['dev'].':'.$file['ino'].':'.$file['mtime'].':'.$file['size'];
            if (($this->files[$name]['identity'] ?? null) === $identity) {
                return $this->files[$name]['contents'];
            }

            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }
            try {
                $opened = fstat($handle);
                if ($opened === false || $opened['ino'] !== $file['ino'] || $opened['dev'] !== $file['dev']) {
                    continue;
                }
                $contents = stream_get_contents($handle, 65537);
                if ($contents === false || $contents === '' || strlen($contents) > 65536) {
                    throw new RuntimeException('Secret file is empty, unreadable or oversized.');
                }
                $this->files[$name] = ['identity' => $identity, 'contents' => $contents];

                return $contents;
            } finally {
                fclose($handle);
            }
        }

        throw new RuntimeException('Secret mount changed repeatedly while reading.');
    }

    /**
     * Parses and caches a keyring snapshot keyed by the underlying file identity.
     * Each file is one atomic snapshot: {"active":"kid","keys":{"kid":"base64", "previous":"base64"}}.
     */
    public function keyring(string $file): KeyRing
    {
        $contents = $this->read($file);
        $identity = $this->files[$file]['identity'] ?? '';
        if (isset($this->keyrings[$file]) && $this->keyrings[$file]['identity'] === $identity) {
            return $this->keyrings[$file]['ring'];
        }

        $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! is_array($decoded['keys'] ?? null)) {
            throw new RuntimeException('Invalid secret keyring payload.');
        }

        $active = is_string($decoded['active'] ?? null) ? $decoded['active'] : '';
        /** @var array<string, string> $keys */
        $keys = [];
        foreach ($decoded['keys'] as $kid => $encoded) {
            if (! is_string($kid) || preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $kid) !== 1 || ! is_string($encoded)) {
                continue;
            }
            $bytes = base64_decode($encoded, true);
            if ($bytes === false) {
                throw new RuntimeException('Invalid secret key material.');
            }
            $keys[$kid] = $bytes;
        }

        $ring = new KeyRing($active, $keys);
        $this->keyrings[$file] = ['identity' => $identity, 'ring' => $ring];

        return $ring;
    }

    /**
     * Each file is one atomic snapshot: {"active":"kid","keys":{"kid":"base64", "previous":"base64"}}.
     *
     * @return array{kid: string, key: string}
     */
    public function key(string $file, int $minimumBytes, ?string $kid = null, ?int $maximumBytes = null): array
    {
        $ring = $this->keyring($file);
        $kid ??= $ring->active;
        if (preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $kid) !== 1) {
            throw new RuntimeException('Invalid secret key ID.');
        }
        $key = $ring->key($kid, $minimumBytes, $maximumBytes);
        if ($key === null) {
            throw new RuntimeException('Unknown key ID or invalid secret key size.');
        }

        return ['kid' => $kid, 'key' => $key];
    }
}
