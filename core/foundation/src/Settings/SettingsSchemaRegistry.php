<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings;

use FlexCMS\Foundation\Settings\Exceptions\SettingSecretDowngradeException;
use InvalidArgumentException;

/**
 * Authoritative source of setting security flags (`x-flex-secret`, `public_safe`,
 * `x-flex-levels`, `autoload`, and `envLocked` from `config/settings.php`).
 * Callers of CascadeSettingsStore cannot downgrade or bypass registry flags (ADR-006).
 */
final class SettingsSchemaRegistry
{
    /**
     * @var array<string, array{
     *     isSecret: bool,
     *     publicSafe: bool,
     *     autoload: bool,
     *     allowedLevels: list<string>|null,
     *     envLocked: bool,
     * }>
     */
    private array $definitions = [];

    /** @var array<string, true> */
    private array $envLocked = [];

    /**
     * @param  list<string>  $envLockedKeys  Keys locked by config/*.php (e.g. ['site.theme', 'payments.mode'])
     */
    public function __construct(array $envLockedKeys = [])
    {
        foreach ($envLockedKeys as $key) {
            if ($key !== '') {
                $this->envLocked[$key] = true;
            }
        }
    }

    /**
     * @param  list<string>|null  $allowedLevels  Optional `x-flex-levels` restriction
     */
    public function define(
        string $namespace,
        string $settingKey,
        bool $isSecret = false,
        bool $publicSafe = false,
        bool $autoload = false,
        ?array $allowedLevels = null,
        bool $envLocked = false,
    ): self {
        if ($isSecret && $publicSafe) {
            throw new InvalidArgumentException("Setting schema [{$namespace}.{$settingKey}] cannot be both secret and public_safe.");
        }
        if ($isSecret && $autoload) {
            throw new InvalidArgumentException("Setting schema [{$namespace}.{$settingKey}] cannot be both secret and autoload.");
        }

        $fqKey = $namespace.'.'.$settingKey;
        $this->definitions[$fqKey] = [
            'isSecret' => $isSecret,
            'publicSafe' => $publicSafe,
            'autoload' => $autoload,
            'allowedLevels' => $allowedLevels,
            'envLocked' => $envLocked || isset($this->envLocked[$fqKey]),
        ];

        return $this;
    }

    /**
     * Registers a setting from a JSON Schema-like definition supporting `x-flex-secret` and `x-flex-levels`.
     *
     * @param  array<string, mixed>  $schema
     */
    public function defineFromSchema(string $namespace, string $settingKey, array $schema): self
    {
        $isSecret = (bool) ($schema['x-flex-secret'] ?? false);
        $publicSafe = (bool) ($schema['x-flex-public-safe'] ?? false);
        $autoload = (bool) ($schema['x-flex-autoload'] ?? false);
        $rawLevels = $schema['x-flex-levels'] ?? null;
        $allowedLevels = null;
        if (is_array($rawLevels)) {
            $allowedLevels = [];
            foreach ($rawLevels as $level) {
                if (is_string($level) && $level !== '') {
                    $allowedLevels[] = $level;
                }
            }
        }

        return $this->define(
            namespace: $namespace,
            settingKey: $settingKey,
            isSecret: $isSecret,
            publicSafe: $publicSafe,
            autoload: $autoload,
            allowedLevels: $allowedLevels,
        );
    }

    /**
     * Resolves authoritative flags for a write. Rejects secret downgrades, env-locked writes,
     * and disallowed scope levels.
     *
     * @return array{isSecret: bool, publicSafe: bool, autoload: bool}
     */
    public function resolveFlagsForWrite(
        string $scopeType,
        string $namespace,
        string $settingKey,
        bool $requestedSecret,
        bool $requestedPublicSafe,
        bool $requestedAutoload,
    ): array {
        $fqKey = $namespace.'.'.$settingKey;
        if (isset($this->envLocked[$fqKey])) {
            throw new InvalidArgumentException("Setting [{$fqKey}] is locked by environment configuration.");
        }

        $def = $this->definitions[$fqKey] ?? null;
        if ($def === null) {
            return [
                'isSecret' => $requestedSecret,
                'publicSafe' => $requestedPublicSafe,
                'autoload' => $requestedAutoload,
            ];
        }

        if ($def['envLocked']) {
            throw new InvalidArgumentException("Setting [{$fqKey}] is locked by environment configuration.");
        }

        if ($def['allowedLevels'] !== null && ! in_array($scopeType, $def['allowedLevels'], true)) {
            throw new InvalidArgumentException(sprintf(
                'Setting [%s] is not editable at scope level [%s].',
                $fqKey,
                $scopeType,
            ));
        }

        if ($def['isSecret'] && ! $requestedSecret) {
            throw new SettingSecretDowngradeException(
                $namespace,
                $settingKey,
                "Setting [{$fqKey}] is marked x-flex-secret in SettingsSchemaRegistry and cannot be downgraded.",
            );
        }

        $isSecret = $def['isSecret'] || $requestedSecret;
        $publicSafe = $isSecret ? false : ($requestedPublicSafe && $def['publicSafe']);
        $autoload = $isSecret ? false : $requestedAutoload;

        if ($isSecret && $requestedPublicSafe) {
            throw new InvalidArgumentException("Secret setting [{$fqKey}] cannot be marked public_safe.");
        }
        if ($isSecret && $requestedAutoload) {
            throw new InvalidArgumentException("Secret setting [{$fqKey}] cannot be autoloaded.");
        }

        return [
            'isSecret' => $isSecret,
            'publicSafe' => $publicSafe,
            'autoload' => $autoload,
        ];
    }

    public function isEnvLocked(string $namespace, string $settingKey): bool
    {
        $fqKey = $namespace.'.'.$settingKey;

        return isset($this->envLocked[$fqKey]) || (($this->definitions[$fqKey]['envLocked'] ?? false) === true);
    }

    public function isSecret(string $namespace, string $settingKey): bool
    {
        return ($this->definitions[$namespace.'.'.$settingKey]['isSecret'] ?? false) === true;
    }
}
