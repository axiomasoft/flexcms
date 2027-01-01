<?php

declare(strict_types=1);

namespace Flex\Panels\Registries;

use Flex\Foundation\Settings\Data\SettingDefinition;
use Flex\Foundation\Settings\SettingsSchemaRegistry as FoundationSettingsSchemaRegistry;
use Flex\Panels\Data\ScopePath;
use Flex\Panels\Data\SettingsContribution;
use Flex\Sdk\Settings\SettingsDtoContract;
use InvalidArgumentException;

/**
 * Surface-agnostic UI settings form registry holding DTO JSON Schemas and open
 * `SettingsContribution` search metadata. Security flags (`isSecret`, `publicSafe`,
 * `allowedLevels`, `envLocked`) live exclusively in foundation `SettingsSchemaRegistry` (ADR-006, K09).
 */
final class SettingsFormRegistry
{
    private readonly FoundationSettingsSchemaRegistry $foundation;

    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<string, array<class-string<SettingsDtoContract>, array<string, mixed>>> */
    private array $dtoSchemas = [];

    /** @var array<string, SettingsContribution> */
    private array $contributions = [];

    public function __construct(?FoundationSettingsSchemaRegistry $foundation = null)
    {
        $this->foundation = $foundation ?? new FoundationSettingsSchemaRegistry;
    }

    public function foundation(): FoundationSettingsSchemaRegistry
    {
        return $this->foundation;
    }

    /**
     * @param  class-string<SettingsDtoContract>  $dtoClass
     */
    public function registerDto(string $namespace, string $dtoClass): self
    {
        if (trim($namespace) === '') {
            throw new InvalidArgumentException('SettingsFormRegistry namespace must be non-empty.');
        }

        if (isset($this->dtoSchemas[$namespace][$dtoClass])) {
            return $this;
        }

        $schema = $dtoClass::schema();
        $this->dtoSchemas[$namespace][$dtoClass] = $schema;
        $this->mergeSchema($namespace, $schema);
        $this->indexSchemaProperties($namespace, $schema);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public function registerSchema(string $namespace, array $schema): self
    {
        if (trim($namespace) === '') {
            throw new InvalidArgumentException('SettingsFormRegistry namespace must be non-empty.');
        }

        $this->schemas[$namespace] = $schema;
        $this->indexSchemaProperties($namespace, $schema);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function mergeSchema(string $namespace, array $schema): void
    {
        $existing = $this->schemas[$namespace] ?? null;
        if (! is_array($existing)) {
            $this->schemas[$namespace] = $schema;

            return;
        }

        $merged = $existing;
        $existingProps = is_array($existing['properties'] ?? null) ? $existing['properties'] : [];
        $incomingProps = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        if ($existingProps !== [] || $incomingProps !== []) {
            $merged['properties'] = array_replace($existingProps, $incomingProps);
        }

        $existingRequired = is_array($existing['required'] ?? null) ? array_values(array_filter($existing['required'], is_string(...))) : [];
        $incomingRequired = is_array($schema['required'] ?? null) ? array_values(array_filter($schema['required'], is_string(...))) : [];
        if ($existingRequired !== [] || $incomingRequired !== []) {
            $merged['required'] = array_values(array_unique([...$existingRequired, ...$incomingRequired]));
        }

        $this->schemas[$namespace] = $merged;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function indexSchemaProperties(string $namespace, array $schema): void
    {
        $properties = $schema['properties'] ?? null;
        if (! is_array($properties)) {
            return;
        }

        foreach ($properties as $settingKey => $propertySchema) {
            if (! is_string($settingKey) || ! is_array($propertySchema)) {
                continue;
            }

            /** @var array<string, mixed> $propertySchema */
            $this->foundation->defineFromSchema($namespace, $settingKey, $propertySchema);

            $fqKey = $namespace.'.'.$settingKey;

            $category = isset($propertySchema['x-flex-category']) && is_string($propertySchema['x-flex-category']) && $propertySchema['x-flex-category'] !== ''
                ? $propertySchema['x-flex-category']
                : $namespace;
            $label = isset($propertySchema['title']) && is_string($propertySchema['title']) && $propertySchema['title'] !== ''
                ? $propertySchema['title']
                : $settingKey;
            $description = isset($propertySchema['description']) && is_string($propertySchema['description'])
                ? $propertySchema['description']
                : '';

            $keywords = [];
            if (isset($propertySchema['x-flex-keywords']) && is_array($propertySchema['x-flex-keywords'])) {
                foreach ($propertySchema['x-flex-keywords'] as $kw) {
                    if (is_string($kw) && $kw !== '') {
                        $keywords[] = $kw;
                    }
                }
            }

            $this->contributions[$fqKey] = new SettingsContribution(
                key: $fqKey,
                category: $category,
                label: $label,
                description: $description,
                keywords: $keywords,
                envLocked: $this->foundation->isEnvLocked($namespace, $settingKey),
                envKey: isset($propertySchema['x-flex-env-key']) && is_string($propertySchema['x-flex-env-key']) ? $propertySchema['x-flex-env-key'] : null,
                value: $propertySchema['default'] ?? null,
                readOnly: (bool) ($propertySchema['readOnly'] ?? false),
            );
        }
    }

    public function registerContribution(SettingsContribution $contribution): self
    {
        $this->contributions[$contribution->key] = $contribution;

        return $this;
    }

    public function isPublicSafe(string $namespace, string $settingKey): bool
    {
        return $this->foundation->definition($namespace, $settingKey)->publicSafe ?? false;
    }

    /**
     * @return list<string>|null
     */
    public function allowedLevels(string $namespace, string $settingKey): ?array
    {
        return $this->foundation->definition($namespace, $settingKey)?->allowedLevels;
    }

    public function validateScopePath(string $namespace, string $settingKey, ScopePath $path): bool
    {
        $def = $this->foundation->definition($namespace, $settingKey);
        if (! $def instanceof SettingDefinition) {
            return true;
        }

        return $def->allowsScope($path->leaf()->scopeType);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function schemaFor(string $namespace): ?array
    {
        return $this->schemas[$namespace] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function schemasFor(string $namespace): array
    {
        if (isset($this->dtoSchemas[$namespace])) {
            return array_values($this->dtoSchemas[$namespace]);
        }

        return isset($this->schemas[$namespace]) ? [$this->schemas[$namespace]] : [];
    }

    /**
     * @return list<class-string<SettingsDtoContract>>
     */
    public function dtoClassesFor(string $namespace): array
    {
        return array_keys($this->dtoSchemas[$namespace] ?? []);
    }

    /**
     * @return array<class-string<SettingsDtoContract>, array<string, mixed>>
     */
    public function dtoSchemasFor(string $namespace): array
    {
        return $this->dtoSchemas[$namespace] ?? [];
    }

    /**
     * @return list<string>
     */
    public function namespaces(): array
    {
        return array_values(array_unique([
            ...array_keys($this->schemas),
            ...array_keys($this->dtoSchemas),
        ]));
    }

    /**
     * @return list<SettingsContribution>
     */
    public function contributions(): array
    {
        return array_values($this->contributions);
    }

    /**
     * @return list<SettingsContribution>
     */
    public function contributionsByCategory(string $category): array
    {
        return array_values(array_filter(
            $this->contributions,
            static fn (SettingsContribution $setting): bool => $setting->category === $category,
        ));
    }

    /**
     * @return list<SettingsContribution>
     */
    public function search(string $query): array
    {
        return array_values(array_filter(
            $this->contributions,
            static fn (SettingsContribution $setting): bool => $setting->matchesQuery($query),
        ));
    }
}
