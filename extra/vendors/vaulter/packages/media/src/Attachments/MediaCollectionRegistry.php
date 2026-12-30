<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use Packman\Attributes\Api;

/**
 * Registry of named {@see MediaCollectionDefinition} slots declared by a host model.
 */
#[Api(since: '1.0')]
final class MediaCollectionRegistry
{
    /** @var array<string, MediaCollectionDefinition> */
    private array $collections = [];

    public function add(string $name): MediaCollectionDefinition
    {
        $definition = new MediaCollectionDefinition($name);
        $this->collections[$name] = $definition;

        return $definition;
    }

    public function get(string $name): ?MediaCollectionDefinition
    {
        return $this->collections[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->collections[$name]);
    }

    /** @return array<string, MediaCollectionDefinition> */
    public function all(): array
    {
        return $this->collections;
    }
}
