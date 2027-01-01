<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Support;

use Override;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Contracts\Registry\ModuleStorage;

/** @internal Package composition type. */
#[Internal]
final readonly class ModulesOptions implements ModuleStorage, OptionsFactory
{
    public const string CENTRAL_RECORDS_TABLE = 'mod_central_records';

    /**
     * @param  list<string>  $packageTypes
     * @param  list<list<string>>  $extraKeys
     * @param  list<class-string<ModuleDefinition>>  $localModules
     */
    public function __construct(
        public ?string $connection = null,
        public ?string $cacheStore = null,
        public int $cacheTtl = 3600,
        public string $cachePrefix = 'modules',
        public array $packageTypes = ModuleDiscovery::DEFAULT_PACKAGE_TYPES,
        public array $extraKeys = ModuleDiscovery::DEFAULT_EXTRA_KEYS,
        public string $configRoot = 'modules',
        public string $cachePath = 'bootstrap/cache/modules.php',
        public string $lockKey = 'modules:lifecycle-graph',
        public string $compilerPackage = 'axiomasoft/packman-modules',
        public string $modulesTable = 'mod_modules',
        public string $recordsTable = 'mod_records',
        public string $lifecycleLogTable = 'mod_lifecycle_log',
        public string $registrySchema = 'packman-registry/1',
        public string $compileCommand = 'modules:compile',
        public string $ddlMode = 'runtime_ddl',
        public string $installedJsonPath = 'vendor/composer/installed.json',
        public array $localModules = [],
        public string $defaultEdition = 'standard',
    ) {}

    /** @param  array<array-key, mixed>  $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'modules'): self
    {
        $violations = new ConfigurationValidator;

        $connection = $config['connection'] ?? null;

        if ($connection !== null && (! is_string($connection) || trim($connection) === '' || $connection !== trim($connection))) {
            $violations->add(path: 'connection', message: 'must be null or a non-blank connection name without surrounding whitespace');
            $connection = null;
        }

        $cache = is_array($config['cache'] ?? null) ? $config['cache'] : [];
        $cacheStore = self::nullableNonEmptyString($cache['store'] ?? null);
        $cacheTtl = self::positiveInt(violations: $violations, path: 'cache.ttl', value: $cache['ttl'] ?? 3600);
        $cachePrefix = self::nonEmpty(violations: $violations, path: 'cache.prefix', value: $cache['prefix'] ?? 'modules');

        $packageTypes = self::nonEmptyStringList(
            violations: $violations,
            path: 'package_types',
            value: $config['package_types'] ?? ModuleDiscovery::DEFAULT_PACKAGE_TYPES,
        );
        $extraKeys = self::extraKeyPaths(
            violations: $violations,
            path: 'extra_keys',
            value: $config['extra_keys'] ?? ModuleDiscovery::DEFAULT_EXTRA_KEYS,
        );

        $installedJsonPath = self::safeRelativePath(
            violations: $violations,
            path: 'installed_json_path',
            value: $config['installed_json_path'] ?? 'vendor/composer/installed.json',
            default: 'vendor/composer/installed.json',
        );
        $localModules = self::localModules(
            violations: $violations,
            path: 'local_modules',
            value: $config['local_modules'] ?? [],
        );
        $defaultEdition = self::nonEmpty(violations: $violations, path: 'default_edition', value: $config['default_edition'] ?? 'standard');

        $cachePath = self::safeRelativePath(
            violations: $violations,
            path: 'cache_path',
            value: $config['cache_path'] ?? 'bootstrap/cache/modules.php',
            default: 'bootstrap/cache/modules.php',
        );
        $lockKey = self::nonEmpty(violations: $violations, path: 'lock_key', value: $config['lock_key'] ?? 'modules:lifecycle-graph');
        $compilerPackage = self::nonEmpty(violations: $violations, path: 'compiler_package', value: $config['compiler_package'] ?? 'axiomasoft/packman-modules');

        $tables = is_array($config['tables'] ?? null) ? $config['tables'] : [];
        $modulesTable = self::tableName(violations: $violations, path: 'tables.modules', value: $tables['modules'] ?? 'mod_modules', default: 'mod_modules');
        $recordsTable = self::tableName(violations: $violations, path: 'tables.records', value: $tables['records'] ?? 'mod_records', default: 'mod_records');
        $lifecycleLogTable = self::tableName(violations: $violations, path: 'tables.lifecycle_log', value: $tables['lifecycle_log'] ?? 'mod_lifecycle_log', default: 'mod_lifecycle_log');

        $registrySchema = self::nonEmpty(violations: $violations, path: 'registry_schema', value: $config['registry_schema'] ?? 'packman-registry/1');
        $compileCommand = self::nonEmpty(violations: $violations, path: 'compile_command', value: $config['compile_command'] ?? 'modules:compile');
        $ddlMode = self::ddlMode(violations: $violations, path: 'ddl_mode', value: $config['ddl_mode'] ?? 'runtime_ddl');

        $violations->failIfAny();

        return new self(
            connection: $connection,
            cacheStore: $cacheStore,
            cacheTtl: $cacheTtl,
            cachePrefix: $cachePrefix,
            packageTypes: $packageTypes,
            extraKeys: $extraKeys,
            configRoot: $path !== '' ? $path : 'modules',
            cachePath: $cachePath,
            lockKey: $lockKey,
            compilerPackage: $compilerPackage,
            modulesTable: $modulesTable,
            recordsTable: $recordsTable,
            lifecycleLogTable: $lifecycleLogTable,
            registrySchema: $registrySchema,
            compileCommand: $compileCommand,
            ddlMode: $ddlMode,
            installedJsonPath: $installedJsonPath,
            localModules: $localModules,
            defaultEdition: $defaultEdition,
        );
    }

    private static function ddlMode(ConfigurationValidator $violations, string $path, mixed $value): string
    {
        if (is_string($value) && in_array($value, ['runtime_ddl', 'schema_set_managed'], true)) {
            return $value;
        }

        $violations->add(path: $path, message: 'must be "runtime_ddl" or "schema_set_managed"');

        return 'runtime_ddl';
    }

    private static function safeRelativePath(ConfigurationValidator $violations, string $path, mixed $value, string $default): string
    {
        if (! is_string($value) || $value === '' || str_contains($value, "\0")) {
            $violations->add(path: $path, message: 'must be a non-empty path without null bytes');

            return $default;
        }

        $split = preg_split('/[\/\\\\]+/', $value);
        $segments = is_array($split) ? $split : [];

        if (in_array('..', $segments, true)) {
            $violations->add(path: $path, message: 'must not contain ".." path traversal segments');

            return $default;
        }

        return $value;
    }

    /** @return list<class-string<ModuleDefinition>> */
    private static function localModules(ConfigurationValidator $violations, string $path, mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $violations->add(path: $path, message: 'must be a list of ModuleDefinition class names');

            return [];
        }

        $classes = [];

        foreach ($value as $index => $item) {
            if (! is_string($item) || $item === '' || ! is_subclass_of($item, ModuleDefinition::class)) {
                $violations->add(path: "{$path}.{$index}", message: 'must be a class-string implementing '.ModuleDefinition::class);

                continue;
            }

            $classes[] = $item;
        }

        return array_values(array_unique($classes));
    }

    private static function tableName(ConfigurationValidator $violations, string $path, mixed $value, string $default): string
    {
        if ($value === self::CENTRAL_RECORDS_TABLE) {
            $violations->add(path: $path, message: 'is reserved for central module ownership');

            return $default;
        }

        if (is_string($value) && strlen($value) <= 63 && preg_match('/\A[a-z_][a-z0-9_]*\z/', $value) === 1) {
            return $value;
        }

        $violations->add(path: $path, message: 'must be a valid lowercase SQL identifier matching ^[a-z_][a-z0-9_]*$');

        return $default;
    }

    private static function nonEmpty(ConfigurationValidator $violations, string $path, mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        $violations->add(path: $path, message: 'must be a non-empty string');

        return 'invalid';
    }

    private static function nullableNonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function positiveInt(ConfigurationValidator $violations, string $path, mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        $violations->add(path: $path, message: 'must be a positive integer');

        return 1;
    }

    /** @return list<string> */
    private static function nonEmptyStringList(ConfigurationValidator $violations, string $path, mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            $violations->add(path: $path, message: 'must be a non-empty list of non-empty strings');

            return ModuleDiscovery::DEFAULT_PACKAGE_TYPES;
        }

        $result = [];

        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                $violations->add(path: $path, message: 'must contain only non-empty strings');

                return ModuleDiscovery::DEFAULT_PACKAGE_TYPES;
            }

            $result[] = $item;
        }

        return $result;
    }

    /** @return list<list<string>> */
    private static function extraKeyPaths(ConfigurationValidator $violations, string $path, mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            $violations->add(path: $path, message: 'must be a non-empty list of key paths');

            return ModuleDiscovery::DEFAULT_EXTRA_KEYS;
        }

        $paths = [];

        foreach ($value as $segmentList) {
            if (is_string($segmentList) && $segmentList !== '') {
                $paths[] = array_values(array_filter(explode('.', $segmentList), static fn (string $part): bool => $part !== ''));

                continue;
            }

            if (! is_array($segmentList) || $segmentList === []) {
                $violations->add(path: $path, message: 'must contain non-empty key path lists');

                return ModuleDiscovery::DEFAULT_EXTRA_KEYS;
            }

            $normalized = [];

            foreach ($segmentList as $segment) {
                if (! is_string($segment) || $segment === '') {
                    $violations->add(path: $path, message: 'key path segments must be non-empty strings');

                    return ModuleDiscovery::DEFAULT_EXTRA_KEYS;
                }

                $normalized[] = $segment;
            }

            $paths[] = $normalized;
        }

        return $paths;
    }
}
