<?php

declare(strict_types=1);

namespace Flex\AdminKit\Components;

use DomainException;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\SettingsSchemaRegistry;
use Flex\Panels\Registries\SettingsFormRegistry;
use Illuminate\Database\ConnectionInterface;

/**
 * Generates safe Filament 5 settings forms from JSON Schema DTOs (ADR-007, K10):
 * - Saves ONLY explicitly changed/overridden keys (never flattens inherited cascade layers).
 * - Resets overrides back to parent layers via `CascadeSettingsStore::forget()`.
 * - Secret fields (`x-flex-secret: true`) ALWAYS hydrate as `null` in Livewire state,
 *   render with `->password()->placeholder('••••')->dehydrated(fn ($s) => filled($s))`,
 *   and never overwrite existing secrets with `'••••'` or empty strings.
 * - Enforces `expectedVersion` optimistic locking and `envLocked` read-only protection.
 */
final class JsonSchemaSettingsForm
{
    public const string SECRET_PLACEHOLDER = '••••';

    /**
     * @param  array<string, mixed>  $schema
     * @return list<Component>
     */
    public static function buildFields(
        string $namespace,
        array $schema,
        ?SettingsSchemaRegistry $registry = null,
        ?string $scopeType = null,
        ?SettingsFormRegistry $formRegistry = null,
    ): array {
        $authoritative = $registry ?? $formRegistry?->foundation();
        $properties = $schema['properties'] ?? null;
        if (! is_array($properties)) {
            return [];
        }

        $components = [];
        foreach ($properties as $key => $rawProperty) {
            if (! is_string($key) || ! is_array($rawProperty)) {
                continue;
            }
            $property = $rawProperty;
            $label = isset($property['title']) && is_string($property['title']) && $property['title'] !== ''
                ? $property['title']
                : $key;
            $isSecret = (bool) ($property['x-flex-secret'] ?? false)
                || ($authoritative instanceof SettingsSchemaRegistry && $authoritative->isSecret($namespace, $key));
            $isEnvLocked = $authoritative instanceof SettingsSchemaRegistry && $authoritative->isEnvLocked($namespace, $key);
            $isReadOnly = (bool) ($property['readOnly'] ?? false) || $isEnvLocked;

            $allowedLevels = $property['x-flex-levels'] ?? null;
            if (! $isReadOnly && $scopeType !== null && is_array($allowedLevels) && ! in_array($scopeType, $allowedLevels, true)) {
                $isReadOnly = true;
            }

            if ($isSecret) {
                $field = TextInput::make($key)
                    ->label($label)
                    ->password()
                    ->placeholder(self::SECRET_PLACEHOLDER)
                    ->dehydrated(static fn (mixed $state): bool => filled($state) && $state !== self::SECRET_PLACEHOLDER);
                if (isset($property['maxLength']) && is_int($property['maxLength'])) {
                    $field->maxLength($property['maxLength']);
                }
                if ($isReadOnly) {
                    $field->disabled();
                }
                $components[] = $field;

                continue;
            }

            $type = $property['type'] ?? 'string';
            $primaryType = is_array($type) ? (string) (array_values(array_filter($type, static fn (mixed $t): bool => $t !== 'null'))[0] ?? 'string') : (string) $type;

            if ($primaryType === 'boolean') {
                $field = Toggle::make($key)->label($label);
                if ($isReadOnly) {
                    $field->disabled();
                }
                $components[] = $field;

                continue;
            }

            if (isset($property['enum']) && is_array($property['enum'])) {
                $options = [];
                foreach ($property['enum'] as $opt) {
                    if (is_string($opt) || is_int($opt)) {
                        $options[(string) $opt] = (string) $opt;
                    }
                }
                $field = Select::make($key)->label($label)->options($options);
                if ($isReadOnly) {
                    $field->disabled();
                }
                $components[] = $field;

                continue;
            }

            $field = TextInput::make($key)->label($label);
            if ($primaryType === 'integer' || $primaryType === 'number') {
                $field->numeric();
            }
            if (isset($property['maxLength']) && is_int($property['maxLength'])) {
                $field->maxLength($property['maxLength']);
            }
            if ($isReadOnly) {
                $field->disabled();
            }
            $components[] = $field;
        }

        return $components;
    }

    /**
     * Builds one Filament Section per registered settings DTO (or fallback schema) for a module.
     *
     * @return list<Section>
     */
    public static function buildSectionsForModule(
        string $moduleId,
        SettingsFormRegistry $formRegistry,
        ?SettingsSchemaRegistry $registry = null,
        ?string $scopeType = null,
    ): array {
        $sections = [];
        $dtoSchemas = $formRegistry->dtoSchemasFor($moduleId);

        if ($dtoSchemas !== []) {
            foreach ($dtoSchemas as $dtoClass => $schema) {
                $heading = is_string($schema['title'] ?? null) && $schema['title'] !== ''
                    ? $schema['title']
                    : basename(str_replace('\\', '/', $dtoClass));

                $sections[] = Section::make($heading)->schema(
                    self::buildFields($moduleId, $schema, $registry, $scopeType, $formRegistry),
                );
            }

            return $sections;
        }

        foreach ($formRegistry->schemasFor($moduleId) as $schema) {
            $heading = is_string($schema['title'] ?? null) && $schema['title'] !== ''
                ? $schema['title']
                : $moduleId;

            $sections[] = Section::make($heading)->schema(
                self::buildFields($moduleId, $schema, $registry, $scopeType, $formRegistry),
            );
        }

        return $sections;
    }

    /**
     * Hydrates settings state for a specific scope level.
     * Secrets NEVER enter the returned `state` array (always `null`).
     *
     * @param  array<string, mixed>  $schema
     * @param  list<array{0: string, 1: ?string, 2: ?string, 3?: ?string}>|null  $scopeChain
     * @return array{
     *     state: array<string, mixed>,
     *     overrides: array<string, bool>,
     *     versions: array<string, int>,
     *     hasSecrets: array<string, bool>,
     *     envLocked: array<string, bool>,
     * }
     */
    public static function hydrateForScope(
        CascadeSettingsStore $store,
        ConnectionInterface $connection,
        string $namespace,
        array $schema,
        string $scopeType,
        ?string $tenantId = null,
        ?string $scopeId = null,
        ?string $scopeKey = null,
        ?SettingsSchemaRegistry $registry = null,
        ?array $scopeChain = null,
        ?SettingsFormRegistry $formRegistry = null,
    ): array {
        $authoritative = $registry ?? $formRegistry?->foundation();
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $state = [];
        $overrides = [];
        $versions = [];
        $hasSecrets = [];
        $envLocked = [];

        $directRows = self::loadScopeRows($connection, $namespace, $scopeType, $tenantId, $scopeId, $scopeKey);

        foreach ($properties as $key => $rawProperty) {
            if (! is_string($key) || ! is_array($rawProperty)) {
                continue;
            }
            $isSecret = (bool) ($rawProperty['x-flex-secret'] ?? false)
                || ($authoritative instanceof SettingsSchemaRegistry && $authoritative->isSecret($namespace, $key));
            $envLocked[$key] = $authoritative instanceof SettingsSchemaRegistry && $authoritative->isEnvLocked($namespace, $key);

            $row = $directRows[$key] ?? null;
            $overrides[$key] = $row !== null;
            if ($row !== null) {
                $versions[$key] = $row['version'];
            }

            if ($isSecret) {
                // CRITICAL (K10): Decrypted secrets must NEVER enter Livewire snapshots.
                $state[$key] = null;
                $hasSecrets[$key] = $row !== null
                    || $store->get($namespace, $key, $tenantId, $scopeId, forGuest: false, scopeKey: $scopeKey, scopeChain: $scopeChain) !== null;

                continue;
            }

            $hasSecrets[$key] = false;
            if ($row !== null) {
                $state[$key] = $row['value'];
            } else {
                $effective = $store->get($namespace, $key, $tenantId, $scopeId, forGuest: false, scopeKey: $scopeKey, scopeChain: $scopeChain);
                $state[$key] = $effective ?? ($rawProperty['default'] ?? null);
            }
        }

        return [
            'state' => $state,
            'overrides' => $overrides,
            'versions' => $versions,
            'hasSecrets' => $hasSecrets,
            'envLocked' => $envLocked,
        ];
    }

    /**
     * Saves ONLY explicitly changed/overridden keys to `CascadeSettingsStore`.
     * Never writes unchanged inherited values and never overwrites secrets with null/empty/`••••`.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $submittedState
     * @param  array<string, mixed>  $baselineState
     * @param  array<string, int>  $expectedVersions
     * @return list<string> Keys that were actually persisted
     */
    public static function saveOverrides(
        CascadeSettingsStore $store,
        string $namespace,
        array $schema,
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        array $submittedState,
        array $baselineState = [],
        array $expectedVersions = [],
        ?string $scopeKey = null,
        ?SettingsSchemaRegistry $foundationSchemas = null,
    ): array {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $saved = [];

        foreach ($submittedState as $key => $value) {
            if (! isset($properties[$key]) || ! is_array($properties[$key])) {
                continue;
            }
            $property = $properties[$key];
            $isSecret = (bool) ($property['x-flex-secret'] ?? false)
                || ($foundationSchemas instanceof SettingsSchemaRegistry && $foundationSchemas->isSecret($namespace, $key));

            if ($isSecret) {
                if ($value === null || $value === '' || $value === self::SECRET_PLACEHOLDER) {
                    continue;
                }
            } else {
                if (array_key_exists($key, $baselineState) && $baselineState[$key] === $value) {
                    continue;
                }
            }

            if ($foundationSchemas instanceof SettingsSchemaRegistry && $foundationSchemas->isEnvLocked($namespace, $key)) {
                throw new DomainException("Setting '{$namespace}.{$key}' is locked by environment configuration.");
            }
            if ((bool) ($property['readOnly'] ?? false)) {
                throw new DomainException("Setting '{$namespace}.{$key}' is read-only.");
            }

            $publicSafe = ! $isSecret && (bool) ($property['x-flex-public-safe'] ?? false);
            $autoload = ! $isSecret && (bool) ($property['x-flex-autoload'] ?? false);
            $expectedVersion = $expectedVersions[$key] ?? null;

            $store->put(
                scopeType: $scopeType,
                tenantId: $tenantId,
                scopeId: $scopeId,
                namespace: $namespace,
                settingKey: $key,
                value: $value,
                isSecret: $isSecret,
                publicSafe: $publicSafe,
                autoload: $autoload,
                scopeKey: $scopeKey,
                expectedVersion: $expectedVersion,
            );
            $saved[] = $key;
        }

        return $saved;
    }

    /**
     * Resets an explicit override at `$scopeType` back to the parent cascade layer via `forget()`.
     */
    public static function resetOverride(
        CascadeSettingsStore $store,
        string $namespace,
        string $settingKey,
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        ?string $scopeKey = null,
        ?int $expectedVersion = null,
    ): bool {
        return $store->forget(
            scopeType: $scopeType,
            tenantId: $tenantId,
            scopeId: $scopeId,
            namespace: $namespace,
            settingKey: $settingKey,
            scopeKey: $scopeKey,
            expectedVersion: $expectedVersion,
        );
    }

    /**
     * @return array<string, array{value: mixed, version: int, isSecret: bool}>
     */
    private static function loadScopeRows(
        ConnectionInterface $connection,
        string $namespace,
        string $scopeType,
        ?string $tenantId,
        ?string $scopeId,
        ?string $scopeKey,
    ): array {
        $query = $connection->table('sys_settings')
            ->where('namespace', $namespace)
            ->where('scope_type', $scopeType);

        $tenantId === null ? $query->whereNull('tenant_id') : $query->where('tenant_id', $tenantId);
        $scopeId === null ? $query->whereNull('scope_id') : $query->where('scope_id', $scopeId);
        $scopeKey === null ? $query->whereNull('scope_key') : $query->where('scope_key', $scopeKey);

        $rows = $query->get(['setting_key', 'value_json', 'is_secret', 'version']);
        $out = [];
        foreach ($rows as $row) {
            if (! is_string($row->setting_key ?? null)) {
                continue;
            }
            $isSecret = (bool) ($row->is_secret ?? false);
            $decoded = (! $isSecret && is_string($row->value_json ?? null))
                ? json_decode($row->value_json, true, 512, JSON_THROW_ON_ERROR)
                : null;
            $out[$row->setting_key] = [
                'value' => $decoded,
                'version' => is_numeric($row->version ?? null) ? (int) $row->version : 1,
                'isSecret' => $isSecret,
            ];
        }

        return $out;
    }
}
