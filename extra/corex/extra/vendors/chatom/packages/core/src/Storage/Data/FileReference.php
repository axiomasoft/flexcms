<?php

declare(strict_types=1);

namespace Chatom\Storage\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Storage\Enums\MediaKind;
use Packman\Attributes\Api;

/** A file of a message as the core knows it: what a file provider hands to MessageView hydration. */
#[Api(since: '1.0')]
final readonly class FileReference
{
    /** @param array<string, mixed> $meta server-authoritative facts, JSON-schema validated */
    public function __construct(
        public int $index,
        public MediaKind $kind,
        public string $url,
        public int $sizeBytes,
        public ?string $name = null,
        array $meta = [],
    ) {
        $this->meta = ImmutableJson::object($meta);
    }

    /** @var array<string, mixed> */
    public array $meta;

    /** @return array{type: string, url: string, size_bytes: int, name: string|null, meta: array<string, mixed>, index: int} */
    public function toArray(): array
    {
        return [
            'type' => $this->kind->value,
            'url' => $this->url,
            'size_bytes' => $this->sizeBytes,
            'name' => $this->name,
            'meta' => $this->meta,
            'index' => $this->index,
        ];
    }
}
