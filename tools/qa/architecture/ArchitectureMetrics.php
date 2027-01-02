<?php

declare(strict_types=1);

namespace FlexQa\Architecture;

use Nette\Neon\Neon;
use PhpParser\ParserFactory;

require_once __DIR__.'/ReachabilityGraph.php';

final class ArchitectureMetrics
{
    /** @return array<string, mixed> */
    public static function collect(string $log = '', bool $details = false): array
    {
        $review = $details ? new ArchitectureReview : null;
        [$owners, $prefixes, $composer] = self::discover();
        $imports = array_fill_keys(array_keys($composer), []);
        $history = new History($log, $owners);
        $parser = (new ParserFactory)->createForHostVersion();
        $files = $methods = $groups = $copies = $peaks = [];
        foreach ($owners as $path => $package) {
            $code = file_get_contents($path);
            if ($code === false) {
                throw new \RuntimeException("Cannot read $path");
            }
            $source = new SourceMetrics($parser, $path, $code, $review);
            if ($review instanceof ArchitectureReview && $source->counts['suppressions'] > 0) {
                $review->rows['suppressions'][$path] = $source->counts['suppressions'];
            }
            foreach ($source->imports as $use) {
                $target = self::owner($use, $prefixes);
                if ($target !== null && $target !== $package) {
                    $source->counts['crossImports']++;
                    $imports[$package][$target] = ($imports[$package][$target] ?? 0) + 1;
                }
            }
            $files[$path] = $source->counts;
            $files[$path]['touches'] = $history->touches[$path] ?? 0;
            $files[$path]['churn'] = $history->churn[$path] ?? 0;
            foreach (['cc', 'depth', 'params', 'loc'] as $key) {
                $files[$path]['max'.ucfirst($key)] = max([0, ...array_column($source->methods, $key)]);
            }
            foreach ($source->methods as $method) {
                if ($method['cc'] === $files[$path]['maxCc']) {
                    $peaks[$path] ??= $method['location'];
                }
                if ($method['hash'] !== null) {
                    $copies[$method['hash']][] = [$path, $method['location']];
                }
                unset($method['hash']);
                $methods[] = $method;
                $groups[$package][] = $method;
            }
        }

        $duplicates = [];
        foreach ($copies as $hash => $locations) {
            if (count($locations) > 1) {
                $duplicates[] = array_column($locations, 1);
                if ($review instanceof ArchitectureReview) {
                    $review->rows['duplicates'][$hash] = preg_replace('/:\d+ /', ' ', array_column($locations, 1));
                }
                foreach ($locations as [$file]) {
                    $files[$file]['duplicates']++;
                }
            }
        }
        $cwd = getcwd();
        $unreachable = ReachabilityGraph::reportUnreachable(is_string($cwd) ? $cwd : '.');
        $packages = [];
        foreach ($imports as $package => $edges) {
            $members = array_intersect_key($files, array_filter($owners, static fn (string $owner): bool => $owner === $package));
            $packages[$package] = self::summary($members, $groups[$package] ?? []);
            $packages[$package]['fanOut'] = count($edges);
            $packages[$package]['fanIn'] = count(array_column($imports, $package));
            $unreachedPkg = $unreachable['packages'][$package] ?? ['files' => 0, 'loc' => 0, 'apiSpi' => ['files' => 0, 'loc' => 0], 'testing' => ['files' => 0, 'loc' => 0]];
            $packages[$package]['unreachableFiles'] = $unreachedPkg['files'];
            $packages[$package]['unreachableLoc'] = $unreachedPkg['loc'];
            $packages[$package]['unreachableApiSpiFiles'] = $unreachedPkg['apiSpi']['files'];
            $packages[$package]['unreachableApiSpiLoc'] = $unreachedPkg['apiSpi']['loc'];
            $packages[$package]['unreachableTestingFiles'] = $unreachedPkg['testing']['files'];
            $packages[$package]['unreachableTestingLoc'] = $unreachedPkg['testing']['loc'];
        }

        $hotspots = [];
        foreach ($files as $path => $file) {
            $score = round($file['maxCc'] * (1 + log(1 + $file['touches'], 2)), 2);
            $hotspots[] = ['path' => $path, 'peak' => $peaks[$path] ?? $path, 'score' => $score] + $file;
        }
        $leaders = [];
        foreach (['cc', 'depth', 'params', 'loc'] as $metric) {
            $leaders[$metric] = self::top($methods, $metric);
        }

        /** @var array{parameters: array{excludePaths?: array<mixed>, ignoreErrors?: array<mixed>}} $config */
        $config = Neon::decodeFile('phpstan.neon');
        $summary = self::summary($files, $methods);
        $summary['duplicateGroups'] = count($duplicates);
        $importCycles = self::cycles($imports);
        $composerCycles = self::cycles($composer);
        $summary['importCycles'] = count($importCycles);
        $summary['composerCycles'] = count($composerCycles);
        $summary['excludePaths'] = count(ArchitectureReview::excludedPaths($config['parameters']['excludePaths'] ?? []));
        $summary['ignoreErrors'] = count($config['parameters']['ignoreErrors'] ?? []);
        $summary['unreachableFiles'] = $unreachable['summary']['files'];
        $summary['unreachableLoc'] = $unreachable['summary']['loc'];
        $summary['unreachableApiSpiFiles'] = $unreachable['summary']['apiSpi']['files'];
        $summary['unreachableApiSpiLoc'] = $unreachable['summary']['apiSpi']['loc'];
        $summary['unreachableTestingFiles'] = $unreachable['summary']['testing']['files'];
        $summary['unreachableTestingLoc'] = $unreachable['summary']['testing']['loc'];

        $review?->dependencies('imports', $imports);
        $review?->dependencies('requires', $composer);
        $review?->exclusions('excludePaths', $config['parameters']['excludePaths'] ?? []);
        $review?->exclusions('ignoreErrors', $config['parameters']['ignoreErrors'] ?? []);

        return [
            'schema' => 1,
            'summary' => $summary,
            'packages' => $packages,
            'hotspots' => self::top($hotspots, 'score'),
            'leaders' => $leaders,
            'duplicates' => $duplicates,
            'imports' => $imports,
            'importCycles' => $importCycles,
            'composerCycles' => $composerCycles,
            'phpstanExcludes' => $config['parameters']['excludePaths'] ?? [],
            'unreachable' => [
                'summary' => $unreachable['summary'],
                'packages' => $unreachable['packages'],
            ] + ($review instanceof ArchitectureReview ? ['files' => $unreachable['files']] : []),
            'history' => ['commits' => count($history->commits), 'latest' => $history->commits[0] ?? null, 'cochange' => $history->cochange],
        ] + ($review instanceof ArchitectureReview ? ['review' => $review->rows] : []);
    }

    /** @return array{array<string, string>, array<string, string>, array<string, array<string, int>>} */
    private static function discover(): array
    {
        $prefixes = ['App\\' => 'app'];
        $owners = $names = [];
        $manifests = ['app' => [], 'bootstrapper' => []];
        foreach (self::paths('{core,packages}/*/composer.json') as $manifest) {
            $manifests[dirname($manifest)] = [];
        }
        foreach (array_keys($manifests) as $package) {
            if ($package !== 'app') {
                /** @var array{name: string, require: array<string, string>, autoload: array{psr-4: array<string, mixed>}} $metadata */
                $metadata = json_decode((string) file_get_contents($package.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
                $names[$metadata['name']] = $package;
                $manifests[$package] = array_keys($metadata['require']);
                foreach (array_keys($metadata['autoload']['psr-4']) as $prefix) {
                    $prefixes[$prefix] = $package;
                }
            }
            $dir = $package === 'app' ? 'app' : $package.'/src';
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php' && ! str_ends_with($file->getFilename(), '.blade.php')) {
                    $owners[$file->getPathname()] = $package;
                }
            }
            foreach (self::paths($package.'/blocks/*/Definition.php') as $path) {
                $owners[$path] = $package;
            }
        }
        ksort($owners);
        $composer = array_fill_keys(array_keys($manifests), []);
        foreach ($manifests as $package => $requires) {
            foreach ($requires as $dependency) {
                if (isset($names[$dependency])) {
                    $composer[$package][$names[$dependency]] = 1;
                }
            }
        }

        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return [$owners, $prefixes, $composer];
    }

    /** @return list<string> */
    private static function paths(string $pattern): array
    {
        $paths = glob($pattern, GLOB_BRACE);
        if ($paths === false) {
            throw new \RuntimeException("Cannot list $pattern");
        }

        return $paths;
    }

    /** @param array<string, string> $prefixes */
    private static function owner(string $use, array $prefixes): ?string
    {
        foreach ($prefixes as $prefix => $target) {
            if (str_starts_with($use, $prefix)) {
                return $target;
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<string, int>>  $files
     * @param  list<array<string, int|string>>  $methods
     * @return array<string, int>
     */
    private static function summary(array $files, array $methods): array
    {
        $totals = [];
        foreach ($files as $counts) {
            foreach ($counts as $key => $value) {
                if (! str_starts_with($key, 'max')) {
                    $totals[$key] = ($totals[$key] ?? 0) + $value;
                }
            }
        }
        foreach (['cc', 'loc', 'depth', 'params'] as $key) {
            $values = array_map(intval(...), array_column($methods, $key));
            sort($values);
            $totals['max'.ucfirst($key)] = $values === [] ? 0 : array_last($values);
            $totals['p95'.ucfirst($key)] = $values[(int) ceil(count($values) * 0.95) - 1] ?? 0;
        }

        return $totals;
    }

    /**
     * @param  list<array<string, float|int|string>>  $rows
     * @return list<array<string, float|int|string>>
     */
    private static function top(array $rows, string $key): array
    {
        usort($rows, static fn (array $a, array $b): int => $b[$key] <=> $a[$key]);

        return array_slice($rows, 0, 15);
    }

    /**
     * @param  array<mixed>  $previous
     * @param  array<string, mixed>  $current
     * @return array<string, array<string, int>>
     */
    public static function delta(array $previous, array $current): array
    {
        $before = self::scopes($previous);
        $after = self::scopes($current);
        $sameWindow = ($previous['history']['commits'] ?? 0) === ($current['history']['commits'] ?? 0);
        $changes = [];
        foreach (array_keys($after + $before) as $scope) {
            $old = $before[$scope] ?? [];
            $new = $after[$scope] ?? [];
            foreach (array_keys($new + $old) as $metric) {
                if (! $sameWindow && in_array($metric, ['churn', 'touches'], true)) {
                    continue;
                }
                $difference = ($new[$metric] ?? 0) - ($old[$metric] ?? 0);
                if ($difference !== 0) {
                    $changes[$scope][$metric] = $difference;
                }
            }
        }

        return $changes;
    }

    /**
     * @param  array<mixed>  $report
     * @return array<string, array<string, int>>
     */
    private static function scopes(array $report): array
    {
        if (($report['schema'] ?? null) !== 1 || ! is_array($report['summary'] ?? null) || ! is_array($report['packages'] ?? null)) {
            throw new \InvalidArgumentException('Incompatible baseline');
        }
        $scopes = [];
        foreach (['summary' => $report['summary']] + $report['packages'] as $name => $values) {
            if (! is_string($name) || ! is_array($values)) {
                throw new \InvalidArgumentException('Invalid scope');
            }
            foreach ($values as $key => $value) {
                if (! is_string($key) || ! is_int($value)) {
                    throw new \InvalidArgumentException('Invalid metric');
                }
                $scopes[$name][$key] = $value;
            }
        }

        return $scopes;
    }

    /**
     * Mutually reachable packages form a single strongly connected component.
     *
     * @param  array<string, array<string, int>>  $graph
     * @return list<list<string>>
     */
    public static function cycles(array $graph): array
    {
        $reach = $graph;
        foreach ($graph as $via => $_) {
            foreach ($reach as $from => $edges) {
                if (isset($edges[$via])) {
                    $reach[$from] += $reach[$via];
                }
            }
        }
        $cycles = [];
        foreach ($reach as $from => $edges) {
            if (isset($edges[$from])) {
                $members = array_filter(array_keys($edges), static fn (string $to): bool => isset($reach[$to][$from]));
                sort($members);
                $cycles[$members[0]] = $members;
            }
        }

        return array_values($cycles);
    }
}
