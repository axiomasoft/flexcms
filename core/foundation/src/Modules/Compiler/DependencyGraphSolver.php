<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Compiler;

use FlexCMS\Foundation\Modules\Data\ModuleDescriptor;
use FlexCMS\Foundation\Modules\Exceptions\ModuleCompilationException;

/**
 * Resolves module dependency order using SemVer validation and deterministic Kahn topological sort.
 * Detects missing dependencies, version mismatches, and exact cycles (A -> B -> A).
 */
final readonly class DependencyGraphSolver
{
    /**
     * @param  list<ModuleDescriptor>  $descriptors
     * @return list<ModuleDescriptor>
     */
    public function solve(array $descriptors): array
    {
        /** @var array<string, ModuleDescriptor> $byName */
        $byName = [];
        foreach ($descriptors as $descriptor) {
            if (isset($byName[$descriptor->name])) {
                throw new ModuleCompilationException(
                    ModuleCompilationException::DUPLICATE_MODULE,
                    "Duplicate module declaration for '{$descriptor->name}'.",
                    ['module' => $descriptor->name],
                );
            }
            $byName[$descriptor->name] = $descriptor;
        }

        /** @var array<string, int> $inDegree */
        $inDegree = [];
        /** @var array<string, list<string>> $dependents */
        $dependents = [];
        /** @var array<string, list<string>> $dependencies */
        $dependencies = [];

        foreach ($byName as $name => $_descriptor) {
            $inDegree[$name] = 0;
            $dependents[$name] = [];
            $dependencies[$name] = [];
        }

        foreach ($byName as $name => $descriptor) {
            foreach ($descriptor->requires as $requiredName => $constraint) {
                if (! isset($byName[$requiredName])) {
                    throw new ModuleCompilationException(
                        ModuleCompilationException::MISSING_DEPENDENCY,
                        "Module '{$name}' requires missing module '{$requiredName}' ({$constraint}).",
                        ['module' => $name, 'requires' => $requiredName, 'constraint' => $constraint],
                    );
                }

                $availableVersion = $byName[$requiredName]->version;
                if (! self::satisfies($availableVersion, $constraint)) {
                    throw new ModuleCompilationException(
                        ModuleCompilationException::VERSION_MISMATCH,
                        "Module '{$name}' requires '{$requiredName}' {$constraint}, but version '{$availableVersion}' is installed.",
                        [
                            'module' => $name,
                            'requires' => $requiredName,
                            'constraint' => $constraint,
                            'actualVersion' => $availableVersion,
                        ],
                    );
                }

                if (! in_array($name, $dependents[$requiredName], true)) {
                    $dependents[$requiredName][] = $name;
                    $dependencies[$name][] = $requiredName;
                    $inDegree[$name]++;
                }
            }
        }

        /** @var list<string> $ready */
        $ready = [];
        foreach ($inDegree as $name => $degree) {
            if ($degree === 0) {
                $ready[] = $name;
            }
        }

        $comparator = static function (string $a, string $b) use ($byName): int {
            $bySource = $byName[$a]->source->precedence() <=> $byName[$b]->source->precedence();

            return $bySource !== 0 ? $bySource : strcmp($a, $b);
        };
        usort($ready, $comparator);

        /** @var list<ModuleDescriptor> $ordered */
        $ordered = [];
        while ($ready !== []) {
            $current = array_shift($ready);
            $ordered[] = $byName[$current];

            foreach ($dependents[$current] as $dependent) {
                $inDegree[$dependent]--;
                if ($inDegree[$dependent] === 0) {
                    $ready[] = $dependent;
                }
            }
            usort($ready, $comparator);
        }

        if (count($ordered) !== count($byName)) {
            $cycle = $this->findCycle($dependencies);
            $label = implode(' -> ', $cycle);

            throw new ModuleCompilationException(
                ModuleCompilationException::CYCLE_DETECTED,
                "Module dependency cycle detected: {$label}",
                ['cycle' => $cycle],
            );
        }

        return $ordered;
    }

    /**
     * Checks whether a concrete version satisfies a SemVer constraint string.
     */
    public static function satisfies(string $version, string $constraint): bool
    {
        $constraint = trim($constraint);
        if (in_array($constraint, ['', '*', '@dev'], true)) {
            return true;
        }

        $parsedVersion = self::parseVersion($version);
        if ($parsedVersion === null) {
            return $constraint === $version;
        }

        $orGroups = preg_split('/\s*\|\|\s*/', $constraint);
        if ($orGroups === false) {
            return false;
        }

        foreach ($orGroups as $group) {
            $group = trim($group);
            if ($group === '') {
                continue;
            }
            if (self::satisfiesAndGroup($parsedVersion, $group)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{int, int, int}  $version
     */
    private static function satisfiesAndGroup(array $version, string $group): bool
    {
        $tokens = preg_split('/[\s,]+/', trim($group));
        if ($tokens === false || $tokens === []) {
            return false;
        }

        foreach ($tokens as $token) {
            if ($token === '' || $token === '*') {
                continue;
            }
            if (! self::satisfiesSingle($version, $token)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{int, int, int}  $version
     */
    private static function satisfiesSingle(array $version, string $token): bool
    {
        if (str_starts_with($token, '^')) {
            $base = self::parseVersion(substr($token, 1));
            if ($base === null) {
                return false;
            }
            if ($base[0] > 0) {
                $upper = [$base[0] + 1, 0, 0];
            } elseif ($base[1] > 0) {
                $upper = [0, $base[1] + 1, 0];
            } else {
                $upper = [0, 0, $base[2] + 1];
            }

            return self::compareVersions($version, $base) >= 0
                && self::compareVersions($version, $upper) < 0;
        }

        if (str_starts_with($token, '~')) {
            $raw = ltrim(substr($token, 1), 'vV');
            $parts = explode('.', $raw);
            $base = self::parseVersion($raw);
            if ($base === null) {
                return false;
            }
            $upper = count($parts) >= 2 ? [$base[0], $base[1] + 1, 0] : [$base[0] + 1, 0, 0];

            return self::compareVersions($version, $base) >= 0
                && self::compareVersions($version, $upper) < 0;
        }

        foreach (['>=', '<=', '!=', '==', '>', '<', '='] as $operator) {
            if (str_starts_with($token, $operator)) {
                $target = self::parseVersion(substr($token, strlen($operator)));
                if ($target === null) {
                    return false;
                }
                $cmp = self::compareVersions($version, $target);

                return match ($operator) {
                    '>=' => $cmp >= 0,
                    '<=' => $cmp <= 0,
                    '>' => $cmp > 0,
                    '<' => $cmp < 0,
                    '!=' => $cmp !== 0,
                    default => $cmp === 0,
                };
            }
        }

        $exact = self::parseVersion($token);

        return $exact !== null && self::compareVersions($version, $exact) === 0;
    }

    /** @return array{int, int, int}|null */
    private static function parseVersion(string $raw): ?array
    {
        $clean = ltrim(trim($raw), 'vV');
        if (preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $clean, $matches) !== 1) {
            return null;
        }

        return [
            (int) $matches[1],
            isset($matches[2]) ? (int) $matches[2] : 0,
            isset($matches[3]) ? (int) $matches[3] : 0,
        ];
    }

    /**
     * @param  array{int, int, int}  $a
     * @param  array{int, int, int}  $b
     */
    private static function compareVersions(array $a, array $b): int
    {
        $major = $a[0] <=> $b[0];
        if ($major !== 0) {
            return $major;
        }

        $minor = $a[1] <=> $b[1];
        if ($minor !== 0) {
            return $minor;
        }

        return $a[2] <=> $b[2];
    }

    /**
     * @param  array<string, list<string>>  $dependencies
     * @return list<string>
     */
    private function findCycle(array $dependencies): array
    {
        $state = []; // 0 = unvisited, 1 = visiting, 2 = done
        $stack = [];
        $found = [];

        $dfs = static function (string $node) use (&$dfs, $dependencies, &$state, &$stack, &$found): bool {
            $state[$node] = 1;
            $stack[] = $node;

            $deps = $dependencies[$node] ?? [];
            sort($deps, SORT_STRING);

            foreach ($deps as $dep) {
                if (($state[$dep] ?? 0) === 1) {
                    $idx = array_search($dep, $stack, true);
                    $slice = array_slice($stack, $idx !== false ? $idx : 0);
                    $slice[] = $dep;
                    $found = $slice;

                    return true;
                }
                if (($state[$dep] ?? 0) === 0 && $dfs($dep)) {
                    return true;
                }
            }

            array_pop($stack);
            $state[$node] = 2;

            return false;
        };

        $nodes = array_keys($dependencies);
        sort($nodes, SORT_STRING);

        foreach ($nodes as $node) {
            if (($state[$node] ?? 0) === 0 && $dfs($node)) {
                return $found;
            }
        }

        return [];
    }
}
