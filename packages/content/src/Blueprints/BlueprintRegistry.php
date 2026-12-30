<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints;

use FlexCMS\Content\Contracts\BlueprintProvider;
use FlexCMS\Content\Enums\ContentKind;

/**
 * Code-first Blueprint registry aggregating TypeDefinitions from modules,
 * BlueprintProviders, and `studio/content-types/*.php` files.
 * Zero database overhead at runtime; deterministic key-sorted introspection.
 */
final class BlueprintRegistry
{
    /** @var array<string, TypeDefinition> */
    private array $definitions = [];

    public function register(TypeDefinition $definition): self
    {
        $this->definitions[$definition->typeKey] = $definition;

        return $this;
    }

    public function registerProvider(BlueprintProvider $provider): self
    {
        foreach ($provider->blueprints() as $definition) {
            $this->register($definition);
        }

        return $this;
    }

    /**
     * Discovers code-first blueprint files returning a {@see TypeDefinition}
     * or a list of {@see TypeDefinition} instances from a directory (e.g. `studio/content-types`).
     */
    public function discoverFromDirectory(string $directory): int
    {
        if (! is_dir($directory)) {
            return 0;
        }

        $files = glob(rtrim($directory, '/').'/*.php');
        if ($files === false || $files === []) {
            return 0;
        }

        sort($files, SORT_STRING);
        $loaded = 0;

        foreach ($files as $file) {
            if (! is_file($file)) {
                continue;
            }
            $result = require $file;
            if ($result instanceof TypeDefinition) {
                $this->register($result);
                $loaded++;
            } elseif (is_array($result)) {
                foreach ($result as $entry) {
                    if ($entry instanceof TypeDefinition) {
                        $this->register($entry);
                        $loaded++;
                    }
                }
            }
        }

        return $loaded;
    }

    public function has(string $typeKey): bool
    {
        return isset($this->definitions[$typeKey]);
    }

    public function get(string $typeKey): ?TypeDefinition
    {
        return $this->definitions[$typeKey] ?? null;
    }

    /** @return list<TypeDefinition> */
    public function all(): array
    {
        $items = $this->definitions;
        ksort($items, SORT_STRING);

        return array_values($items);
    }

    /** @return list<TypeDefinition> */
    public function byKind(ContentKind $kind): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (TypeDefinition $def): bool => $def->contentKind === $kind,
        ));
    }

    /**
     * Machine-readable catalog for AI agents, MCP resources, and CLI introspection.
     *
     * @return list<array<string, mixed>>
     */
    public function describeAll(): array
    {
        return array_map(
            static fn (TypeDefinition $def): array => $def->toArray(),
            $this->all(),
        );
    }
}
