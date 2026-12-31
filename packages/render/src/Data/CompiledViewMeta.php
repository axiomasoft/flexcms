<?php

declare(strict_types=1);

namespace Flex\Render\Data;

/**
 * Immutable integrity metadata for a precompiled Blade template artifact.
 */
final readonly class CompiledViewMeta
{
    public function __construct(
        public string $path,
        public string $sha256,
        public int $bytes,
    ) {}

    /**
     * @param  array{path: string, sha256: string, bytes: int}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            path: $data['path'],
            sha256: $data['sha256'],
            bytes: $data['bytes'],
        );
    }

    /**
     * @return array{path: string, sha256: string, bytes: int}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'sha256' => $this->sha256,
            'bytes' => $this->bytes,
        ];
    }
}
