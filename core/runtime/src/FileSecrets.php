<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use InvalidArgumentException;
use RuntimeException;

final class FileSecrets
{
    /** @var array<string, array{identity: string, contents: string}> */
    private array $files = [];

    public function __construct(private readonly string $directory) {}

    public function read(string $name): string
    {
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}\z/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid secret filename.');
        }

        $path = $this->directory.'/'.$name;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            clearstatcache(true);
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
     * Each file is one atomic snapshot: {"active":"kid","keys":{"kid":"base64", "previous":"base64"}}.
     *
     * @return array{kid: string, key: string}
     */
    public function key(string $file, int $minimumBytes, ?string $kid = null, ?int $maximumBytes = null): array
    {
        $ring = json_decode($this->read($file), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($ring)) {
            throw new RuntimeException('Invalid secret keyring payload.');
        }
        $kid ??= $ring['active'] ?? null;
        if (! is_string($kid) || preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $kid) !== 1) {
            throw new RuntimeException('Invalid secret key ID.');
        }
        $keys = $ring['keys'] ?? null;
        $encoded = is_array($keys) ? ($keys[$kid] ?? null) : null;
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        if ($key === false || strlen($key) < $minimumBytes || ($maximumBytes !== null && strlen($key) > $maximumBytes)) {
            throw new RuntimeException('Unknown key ID or invalid secret key size.');
        }

        return ['kid' => $kid, 'key' => $key];
    }
}
