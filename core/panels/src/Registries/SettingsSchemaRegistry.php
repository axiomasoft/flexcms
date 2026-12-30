<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Registries;

use FlexCMS\Foundation\Settings\SettingsSchemaRegistry as FoundationSettingsSchemaRegistry;
use FlexCMS\Panels\Data\ScopePath;
use FlexCMS\Panels\Data\SettingsContribution;
use FlexCMS\Sdk\Settings\SettingsDtoContract;
use InvalidArgumentException;

/**
 * Surface-agnostic settings schema registry unifying DTO JSON Schemas, open categories,
 * typed `ScopePath` validation, and the authoritative foundation `SettingsSchemaRegistry` (ADR-006, K09).
 */
final class SettingsSchemaRegistry
{
    private readonly FoundationSettingsSchemaRegistry $foundation;

    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<string, class-string<SettingsDtoContract>> */
    private array $dtoClasses = [];

    /** @var array<string, bool> */
    private array $publicSafe = [];

    /** @var array<string, list<string>|null> */
    private array $allowedLevels = [];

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
        $this->dtoClasses[$namespace] = $dtoClass;

        return $this->registerSchema($namespace, $dtoClass::schema());
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public function registerSchema(string $namespace, array $schema): self
    {
        if (trim($namespace) === '') {
            throw new InvalidArgumentException('SettingsSchemaRegistry namespace must be non-empty.');
        }

        $this->schemas[$namespace] = $schema;

        $properties = $schema['properties'] ?? null;
        if (! is_array($properties)) {
            return $this;
        }

        foreach ($properties as $settingKey => $propertySchema) {
            if (! is_string($settingKey) || ! is_array($propertySchema)) {
                continue;
            }

            /** @var array<string, mixed> $propertySchema */
            $this->foundation->defineFromSchema($namespace, $settingKey, $propertySchema);

            $fqKey = $namespace.'.'.$settingKey;
            $this->publicSafe[$fqKey] = (bool) ($propertySchema['x-flex-public-safe'] ?? false);

            $rawLevels = $propertySchema['x-flex-levels'] ?? null;
            $levels = null;
            if (is_array($rawLevels)) {
                $levels = [];
                foreach ($rawLevels as $level) {
                    if (is_string($level) && $level !== '') {
                        $levels[] = $level;
                    }
                }
            }
            $this->allowedLevels[$fqKey] = $levels;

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

        return $this;
    }

    public function registerContribution(SettingsContribution $contribution): self
    {
        $this->contributions[$contribution->key] = $contribution;

        return $this;
    }

    /**
     * @return array{isSecret: bool, publicSafe: bool, autoload: bool}
     */
    public function resolveFlagsForWrite(
        string $scopeType,
        string $namespace,
        string $settingKey,
        bool $requestedSecret = false,
        bool $requestedPublicSafe = false,
        bool $requestedAutoload = false,
    ): array {
        return $this->foundation->resolveFlagsForWrite(
            scopeType: $scopeType,
            namespace: $namespace,
            settingKey: $settingKey,
            requestedSecret: $requestedSecret,
            requestedPublicSafe: $requestedPublicSafe,
            requestedAutoload: $requestedAutoload,
        );
    }

    public function isSecret(string $namespace, string $settingKey): bool
    {
        return $this->foundation->isSecret($namespace, $settingKey);
    }

    public function isPublicSafe(string $namespace, string $settingKey): bool
    {
        return $this->publicSafe[$namespace.'.'.$settingKey] ?? false;
    }

    public function isEnvLocked(string $namespace, string $settingKey): bool
    {
        return $this->foundation->isEnvLocked($namespace, $settingKey);
    }

    /**
     * @return list<string>|null
     */
    public function allowedLevels(string $namespace, string $settingKey): ?array
    {
        return $this->allowedLevels[$namespace.'.'.$settingKey] ?? null;
    }

    public function validateScopePath(string $namespace, string $settingKey, ScopePath $path): bool
    {
        $allowed = $this->allowedLevels($namespace, $settingKey);
        if ($allowed === null) {
            return true;
        }

        return in_array($path->leaf()->scopeType, $allowed, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function schemaFor(string $namespace): ?array
    {
        return $this->schemas[$namespace] ?? null;
    }

    /**
     * @return class-string<SettingsDtoContract>|null
     */
    public function dtoClassFor(string $namespace): ?string
    {
        return $this->dtoClasses[$namespace] ?? null;
    }

    /**
     * @return list<string>
     */
    public function namespaces(): array
    {
        return array_keys($this->schemas);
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
