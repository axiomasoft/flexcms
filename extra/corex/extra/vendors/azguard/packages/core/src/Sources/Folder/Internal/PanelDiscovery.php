<?php

declare(strict_types=1);

namespace AzGuard\Sources\Folder\Internal;

use AzGuard\Attributes\AsSource;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\DuplicatePolicyBindingException;
use AzGuard\Exceptions\Definitions\InvalidPolicyStructureException;
use AzGuard\Panels\Internal\PanelRecipe;
use AzGuard\Policies\Internal\PolicyAttributeReader;
use AzGuard\Roles\BaseRole;
use AzGuard\Sources\Folder\FolderSource;
use BackedEnum;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use ReflectionClass;
use ReflectionEnum;
use UnitEnum;

/**
 * Finds permission enums, policies, roles, scopes and named sources in the folders of a panel.
 *
 * A root is the directory of the panel provider, or a directory passed to `discover()`. Roots keep
 * the layer that added them. The same relative group in two roots is not one group. When the recorded
 * file hashes still match, the classes are taken from the catalog cache and the folders are not parsed.
 */
#[Internal]
final class PanelDiscovery
{
    /** How many times folders were parsed, rather than restored from a matching cache entry. */
    public static int $parsed = 0;

    /**
     * @param  array<mixed>|null  $cached  discovery stored for this panel by the current build, or null
     */
    public static function resolve(PanelRecipe $recipe, Container $container, ?array $cached): DiscoverySnapshot
    {
        $names = self::names($recipe, $container);
        $roots = self::roots($recipe);
        $collected = self::collect($roots, $names);
        $restored = is_array($cached) ? DiscoverySnapshot::fromCache($cached) : null;

        if ($restored !== null && $restored->names === $names && $restored->roots === $roots && $restored->files === $collected['files']) {
            return $restored;
        }

        self::$parsed++;

        return self::parse($recipe->panelId(), $names, $roots, $collected);
    }

    /**
     * @return array{permissions: string, policies: string, roles: string, scopes: string, abilities: string, queries: string, shared: string}
     *
     * @throws InvalidConfigurationException
     * @throws DefinitionException
     */
    public static function names(PanelRecipe $recipe, Container $container): array
    {
        $names = $container->make(AzGuardConfig::class)->discovery();
        $configured = FolderSource::configured($recipe);

        if ($configured !== null) {
            foreach ($configured['source']->folderNames() as $key => $value) {
                if ($value !== null) {
                    $names[$key] = self::validateFolder($key, $value);
                }
            }
        }

        foreach ($names as $key => $value) {
            $names[$key] = self::validateFolder($key, $value);
        }

        self::separate($recipe->panelId(), $names['permissions'], $names['policies']);

        return $names;
    }

    /**
     * Validates a relative discovery folder path against strict identifier segments.
     *
     * @throws InvalidConfigurationException
     */
    public static function validateFolder(string $key, string $value): string
    {
        if ($value === '' || str_contains($value, "\0") || str_contains($value, '\\') || str_starts_with($value, '/')) {
            throw new InvalidConfigurationException('Discovery folder "'.$key.'" must be a relative folder of identifier segments, got '.json_encode($value).'.');
        }

        $folder = trim($value, '/');

        if ($folder === '') {
            throw new InvalidConfigurationException('Discovery folder "'.$key.'" must be a relative folder of identifier segments, got '.json_encode($value).'.');
        }

        foreach (explode('/', $folder) as $segment) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $segment) !== 1) {
                throw new InvalidConfigurationException('Discovery folder "'.$key.'" must be a relative folder of identifier segments, got '.json_encode($value).'.');
            }
        }

        return $folder;
    }

    /**
     * @return list<array{path: string, namespace: ?string, origin: string}>
     *
     * @throws DefinitionException
     */
    private static function roots(PanelRecipe $recipe): array
    {
        $roots = [];
        $provider = $recipe->providerClass();

        if (is_string($provider) && class_exists($provider)) {
            $file = new ReflectionClass($provider)->getFileName();

            if (is_string($file)) {
                $path = realpath(dirname($file));
                $roots[] = [
                    'path' => $path === false ? dirname($file) : $path,
                    'namespace' => new ReflectionClass($provider)->getNamespaceName(),
                    'origin' => PanelRecipe::PROVIDER,
                ];
            }
        }

        foreach ($recipe->layered(PanelRecipe::DISCOVER) as $record) {
            $origin = $record['origin'];
            $label = $origin['kind'] === PanelRecipe::PLUGIN ? PanelRecipe::PLUGIN.':'.$origin['plugin'] : $origin['kind'];

            foreach (is_array($record['value']) ? $record['value'] : [] as $root) {
                if (! is_array($root) || ! is_string($root['path'] ?? null)) {
                    continue;
                }

                $path = realpath($root['path']);

                if ($path === false || ! is_dir($path)) {
                    throw new DefinitionException(
                        'Panel "'.$recipe->panelId().'" discovers '.json_encode($root['path']).', which is not a directory.',
                    );
                }

                $namespace = $root['namespace'] ?? null;
                $roots[] = [
                    'path' => $path,
                    'namespace' => is_string($namespace) && $namespace !== '' ? trim($namespace, '\\') : null,
                    'origin' => $label,
                ];
            }
        }

        return $roots;
    }

    /**
     * @param  list<array{path: string, namespace: ?string, origin: string}>  $roots
     * @param  array{permissions: string, policies: string, roles: string, scopes: string, abilities: string, queries: string, shared: string}  $names
     * @return array{files: array<string, string>, classes: list<array{root: array{path: string, namespace: ?string, origin: string}, kind: string, file: string}>, sources: list<string>}
     */
    private static function collect(array $roots, array $names): array
    {
        $files = [];
        $classes = [];
        $sources = [];

        foreach ($roots as $root) {
            foreach (['permissions', 'policies', 'roles', 'scopes'] as $kind) {
                $directory = $root['path'].'/'.$names[$kind];
                $recursive = $kind === 'permissions' || $kind === 'policies';

                foreach (PhpFileScanner::phpFiles($directory, $recursive, $root['path']) as $file) {
                    $files[$file] = hash('sha256', (string) file_get_contents($file));
                    $classes[] = ['root' => $root, 'kind' => $kind, 'file' => $file];
                }
            }

            foreach (PhpFileScanner::phpFiles($root['path'].'/Sources', false, $root['path']) as $file) {
                $files[$file] = hash('sha256', (string) file_get_contents($file));
                $sources[] = $file;
            }

            if ($root['origin'] === PanelRecipe::PROVIDER) {
                $sharedRoot = dirname($root['path']);
                foreach (PhpFileScanner::phpFiles($sharedRoot.'/'.$names['shared'].'/Sources', false, $sharedRoot) as $file) {
                    $files[$file] = hash('sha256', (string) file_get_contents($file));
                    $sources[] = $file;
                }
            }
        }

        ksort($files, SORT_STRING);

        return ['files' => $files, 'classes' => $classes, 'sources' => $sources];
    }

    /**
     * @param  array{permissions: string, policies: string, roles: string, scopes: string, abilities: string, queries: string, shared: string}  $names
     * @param  list<array{path: string, namespace: ?string, origin: string}>  $roots
     * @param  array{files: array<string, string>, classes: list<array{root: array{path: string, namespace: ?string, origin: string}, kind: string, file: string}>, sources: list<string>}  $collected
     *
     * @throws DefinitionException
     * @throws InvalidPolicyStructureException
     * @throws DuplicatePolicyBindingException
     */
    private static function parse(string $panel, array $names, array $roots, array $collected): DiscoverySnapshot
    {
        /** @var array<string, list<array{class: class-string, path: string, group: string, origin: string}>> $enums */
        $enums = [];
        /** @var array<string, list<array{class: class-string, path: string, group: string, origin: string, for: ?string}>> $policies */
        $policies = [];
        $roles = $roleOrigins = $scopes = $definitions = $granted = [];

        foreach ($collected['classes'] as ['root' => $root, 'kind' => $kind, 'file' => $file]) {
            $resolved = PhpFileScanner::classIn($file, $root['path'], $root['namespace']);

            if ($resolved === null) {
                continue;
            }

            $group = PhpFileScanner::group($file, $root['path'].'/'.$names[$kind]);
            $key = $root['origin']."\0".$root['path']."\0".$group;

            if ($kind === 'permissions' && $resolved['kind'] === 'enum') {
                $enum = $resolved['class'];

                if (! is_subclass_of($enum, BackedEnum::class) || new ReflectionEnum($enum)->getBackingType()?->getName() !== 'string') {
                    continue;
                }

                $enums[$key][] = ['class' => $enum, 'path' => $file, 'group' => $group, 'origin' => $root['origin']];

                foreach (AttributeReader::rows($enum, $group === '' ? null : $group) as $row) {
                    $definitions[] = $row;

                    if ($row['granted_to_all']) {
                        $granted[] = $row['local'];
                    }
                }
            }

            if ($kind === 'policies' && $resolved['kind'] === 'class') {
                $policyFor = PolicyAttributeReader::policyFor($resolved['class'], $panel);
                $policies[$key][] = [
                    'class' => $resolved['class'], 'path' => $file, 'group' => $group, 'origin' => $root['origin'], 'for' => $policyFor,
                ];
            }

            if ($kind === 'roles' && $resolved['kind'] === 'class' && is_subclass_of($resolved['class'], BaseRole::class)) {
                $roles[] = $resolved['class'];
                $roleOrigins[$resolved['class']][] = $root['origin'];
            }

            if ($kind === 'scopes' && $resolved['kind'] === 'class' && is_subclass_of($resolved['class'], AssignmentScopeDefinition::class)) {
                $scopes[] = $resolved['class'];
            }
        }

        $bindings = self::pair($panel, $enums, $policies);
        $sourceClasses = [];

        foreach ($collected['sources'] as $file) {
            $resolved = PhpFileScanner::classIn($file, dirname($file), null);

            if ($resolved === null || $resolved['kind'] !== 'class') {
                continue;
            }

            if (new ReflectionClass($resolved['class'])->getAttributes(AsSource::class) !== []) {
                $sourceClasses[] = $resolved['class'];
            }
        }

        $enumClasses = [];

        foreach ($definitions as $row) {
            $enumName = $row['case']['enum'];

            if (class_exists($enumName)) {
                $enumClasses[$enumName] = $enumName;
            }
        }

        return new DiscoverySnapshot(
            names: $names,
            roots: $roots,
            files: $collected['files'],
            definitions: $definitions,
            roles: array_values(array_unique($roles)),
            scopes: array_values(array_unique($scopes)),
            bindings: $bindings,
            grantedToAll: array_values(array_unique($granted)),
            sources: array_values(array_unique($sourceClasses)),
            enums: array_values($enumClasses),
            fromCache: false,
            roleOrigins: $roleOrigins,
        );
    }

    /**
     * @param  array<string, list<array{class: class-string, path: string, group: string, origin: string}>>  $enums
     * @param  array<string, list<array{class: class-string, path: string, group: string, origin: string, for: ?string}>>  $policies
     * @return list<array{permission: string|array{enum: string, name: string}, policy: class-string, method: string, roots: list<string>}>
     *
     * @throws InvalidPolicyStructureException
     * @throws DuplicatePolicyBindingException
     * @throws DefinitionException
     */
    private static function pair(string $panel, array $enums, array $policies): array
    {
        $bindings = [];
        $bound = [];
        $groups = array_unique([...array_keys($enums), ...array_keys($policies)]);

        foreach ($groups as $key) {
            $groupEnums = $enums[$key] ?? [];
            $explicit = [];
            $unbound = [];

            foreach ($policies[$key] ?? [] as $policy) {
                if ($policy['for'] === null) {
                    $unbound[] = $policy;
                } else {
                    $explicit[] = $policy;
                }
            }

            if (count($groupEnums) === 1 && count($unbound) === 1) {
                self::methods($panel, $unbound[0], $groupEnums[0]['class'], $bindings, $bound);
            } elseif (count($unbound) > 1 || (count($groupEnums) > 1 && count($unbound) > 0)) {
                $paths = [...array_column($groupEnums, 'path'), ...array_column($unbound, 'path')];
                $group = $groupEnums[0]['group'] ?? $unbound[0]['group'];
                $origin = $groupEnums[0]['origin'] ?? $unbound[0]['origin'];

                throw new InvalidPolicyStructureException(
                    'Panel "'.$panel.'" cannot pair the group "'.$group.'" of '.$origin.' ('.implode(', ', $paths)
                    .'): more than one enum or policy has no #[PolicyFor]. Name the enum on the policy.',
                );
            } elseif (count($unbound) === 1) {
                self::methods($panel, $unbound[0], null, $bindings, $bound);
            }

            foreach ($explicit as $policy) {
                self::methods($panel, $policy, $policy['for'], $bindings, $bound);
            }
        }

        return $bindings;
    }

    /**
     * @param  array{class: class-string, path: string, group: string, origin: string, for: ?string}  $policy
     * @param  list<array{permission: string|array{enum: string, name: string}, policy: class-string, method: string, roots: list<string>}>  $bindings
     * @param  array<string, string>  $bound  local name => policy class that already binds it
     *
     * @throws InvalidPolicyStructureException
     * @throws DuplicatePolicyBindingException
     * @throws DefinitionException
     */
    private static function methods(string $panel, array $policy, ?string $enum, array &$bindings, array &$bound): void
    {
        $class = $policy['class'];
        $seen = [];

        foreach (PolicyAttributeReader::decides($class, ownOnly: true) as ['method' => $methodName, 'permission' => $permission]) {
            $target = self::target($permission, $enum, $class, $methodName, $policy['path']);
            $local = $target['local'];

            if (isset($seen[$local])) {
                throw new InvalidPolicyStructureException(
                    $class.'::'.$seen[$local].' and '.$class.'::'.$methodName.' both decide "'.$local
                    .'": one permission is decided by one method ('.$policy['path'].').',
                );
            }

            $seen[$local] = $methodName;
            $owner = $bound[$local] ?? null;

            if ($owner !== null) {
                throw new DuplicatePolicyBindingException(
                    'Permission "'.$local.'" of panel "'.$panel.'" is bound to '.$owner.' and to '.$class
                    .' ('.$policy['origin'].', '.$policy['path'].'): bind a permission to one policy.',
                );
            }

            $bound[$local] = $class;
            $bindings[] = [
                'permission' => $target['stored'],
                'policy' => $class,
                'method' => $methodName,
                'roots' => [$policy['origin']],
            ];
        }
    }

    /**
     * @return array{local: string, stored: string|array{enum: string, name: string}}
     *
     * @throws InvalidPolicyStructureException
     * @throws DefinitionException
     */
    private static function target(UnitEnum|string $permission, ?string $enum, string $class, string $method, string $path): array
    {
        if ($permission instanceof UnitEnum) {
            if (! $permission instanceof BackedEnum || ! is_string($permission->value)) {
                throw new DefinitionException($class.'::'.$method.' decides '.$permission::class.', which is not a string-backed case.');
            }

            if ($enum !== null && $permission::class !== $enum) {
                throw new InvalidPolicyStructureException(
                    $class.'::'.$method.' decides '.$permission::class.'::'.$permission->name.', which is outside '.$enum
                    .' ('.$path.'): #[Decides] names a case of the paired enum, or #[PolicyFor] names that enum.',
                );
            }

            if ($enum === null) {
                throw new InvalidPolicyStructureException(
                    $class.'::'.$method.' decides '.$permission::class.'::'.$permission->name.' but '.$class
                    .' is not paired with an enum ('.$path.'): add #[PolicyFor] or one enum in the same group.',
                );
            }

            return ['local' => $permission->value, 'stored' => ['enum' => $permission::class, 'name' => $permission->name]];
        }

        if ($enum === null || ! is_subclass_of($enum, BackedEnum::class)) {
            throw new InvalidPolicyStructureException(
                $class.'::'.$method.' decides '.json_encode($permission).' but '.$class.' is not paired with an enum ('.$path.').',
            );
        }

        $caseName = PolicyAttributeReader::enumCaseName($enum, $permission);

        if ($caseName !== null) {
            return ['local' => $permission, 'stored' => ['enum' => $enum, 'name' => $caseName]];
        }

        throw new InvalidPolicyStructureException(
            $class.'::'.$method.' decides '.json_encode($permission).', which is not a case of '.$enum.' ('.$path.').',
        );
    }

    /**
     * @throws InvalidConfigurationException
     */
    private static function separate(string $panel, string $permissions, string $policies): void
    {
        $left = trim(str_replace('\\', '/', $permissions), '/');
        $right = trim(str_replace('\\', '/', $policies), '/');
        $nested = $left === $right
            || str_starts_with($left.'/', $right.'/')
            || str_starts_with($right.'/', $left.'/');

        if ($nested) {
            throw new InvalidConfigurationException(
                'Panel "'.$panel.'" uses "'.$permissions.'" for permissions and "'.$policies.'" for policies: the two folders must be different and neither may sit inside the other.',
            );
        }
    }
}
