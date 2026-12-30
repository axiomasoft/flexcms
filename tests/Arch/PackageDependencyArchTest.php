<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class PackageDependencyArchTest extends TestCase
{
    /** @var array<string, string> */
    private const array NAMESPACE_OWNERS = [
        'FlexCMS\\Site\\' => 'site',
        'FlexCMS\\Trust\\' => 'trust',
        'FlexCMS\\Setup\\' => 'setup',
        'FlexCMS\\System\\' => 'system',
        'FlexCMS\\Render\\' => 'render',
        'FlexCMS\\Blocks\\' => 'blocks',
        'FlexCMS\\Content\\' => 'content',
        'FlexCMS\\Publication\\' => 'publication',
        'FlexCMS\\Media\\' => 'media',
        'FlexCMS\\Forms\\' => 'forms',
        'FlexCMS\\Extensions\\' => 'extensions',
        'FlexCMS\\Migrate\\' => 'migrate',
        'FlexStore\\Core\\' => 'products/store/core',
        'FlexStore\\CmsBridge\\' => 'products/store/cms-bridge',
        'FlexStore\\Promotions\\' => 'products/store/promotions',
        'FlexStore\\B2b\\' => 'products/store/b2b',
        'FlexStore\\Subscriptions\\' => 'products/store/subscriptions',
        'FlexStore\\StoredValue\\' => 'products/store/stored-value',
        'FlexChat\\' => 'products/chat',
    ];

    /** @var list<string> */
    private const array CMS_CORE_PACKAGES = [
        'site',
        'trust',
        'setup',
        'system',
        'render',
        'blocks',
        'content',
        'publication',
        'media',
        'forms',
        'extensions',
        'migrate',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_CORE_PREFIXES = [
        'FlexStore\\',
        'Commerz\\',
        'Studio\\Pickup\\',
        'FlexChat\\',
        'Chatom\\',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_TIER1_CORE_PREFIXES = [
        'FlexCMS\\',
        'FlexStore\\',
        'FlexChat\\',
        'App\\',
        'Studio\\',
    ];

    /** @var list<string> */
    private const array EXPECTED_TIER1_CORE_PACKAGES = [
        'core',
        'access',
        'media',
        'custom-fields',
        'intl',
        'search',
        'search-meilisearch',
        'notifications',
        'webhooks',
        'import-export',
        'scheduler',
        'workflow',
        'tenancy',
        'panels',
        'operations',
        'schema',
        'tools',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_VENDOR_PREFIXES = [
        'CoreX\\',
        'FlexCMS\\',
        'FlexStore\\',
        'FlexChat\\',
        'App\\',
    ];

    public function test_package_dependency_graph_is_acyclic_and_respects_layer_boundaries(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        /** @var array<string, array<string, true>> $graph */
        $graph = [];
        $upwardAppViolations = [];
        $coreIsolationViolations = [];
        $extensionsToPublicationViolations = [];
        $blocksIsolationViolations = [];

        $packageDirs = glob($root.'/packages/*', GLOB_ONLYDIR);
        foreach ($packageDirs !== false ? $packageDirs : [] as $dir) {
            $pkg = basename($dir);
            $src = $dir.'/src';
            if (! is_dir($src)) {
                continue;
            }
            $graph[$pkg] = [];

            foreach (self::phpFiles($src) as $file) {
                $rel = substr($file, strlen($root) + 1);
                $ast = $parser->parse((string) file_get_contents($file));
                if ($ast === null) {
                    continue;
                }
                $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);

                foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
                    $fqcn = $nameNode->toString();
                    $line = $nameNode->getStartLine();

                    if (str_starts_with($fqcn, 'App\\')) {
                        $upwardAppViolations[] = "{$rel}:{$line} -> {$fqcn}";
                    }

                    if (in_array($pkg, self::CMS_CORE_PACKAGES, true)) {
                        foreach (self::FORBIDDEN_CORE_PREFIXES as $prefix) {
                            if (str_starts_with($fqcn, $prefix)) {
                                $coreIsolationViolations[] = "{$rel}:{$line} -> {$fqcn}";
                            }
                        }
                    }

                    if ($pkg === 'extensions' && str_starts_with($fqcn, 'FlexCMS\\Publication\\')) {
                        $extensionsToPublicationViolations[] = "{$rel}:{$line} -> {$fqcn}";
                    }

                    if ($pkg === 'blocks') {
                        foreach (['FlexCMS\\Publication\\', 'FlexCMS\\Content\\', 'FlexCMS\\Render\\', 'FlexStore\\', 'Commerz\\', 'FlexChat\\'] as $forbiddenBlockPrefix) {
                            if (str_starts_with($fqcn, $forbiddenBlockPrefix)) {
                                $blocksIsolationViolations[] = "{$rel}:{$line} -> {$fqcn}";
                            }
                        }
                    }

                    $target = self::ownerOf($fqcn);
                    if ($target !== null && $target !== $pkg) {
                        $graph[$pkg][$target] = true;
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($upwardAppViolations)), 'Packages must not import upward App\\* classes.');
        self::assertSame([], array_values(array_unique($coreIsolationViolations)), 'CMS core packages must not import Storefront/Commerz/StudioPickup/Chat.');
        self::assertSame([], array_values(array_unique($extensionsToPublicationViolations)), 'Extensions package must not depend on Publication.');
        self::assertSame([], array_values(array_unique($blocksIsolationViolations)), 'Blocks package must have zero dependencies on Publication, Content, Render, Storefront, Commerz, or Chat.');

        $cycles = self::findCycles($graph);
        self::assertSame([], $cycles, 'Package dependency graph must be acyclic: '.implode('; ', $cycles));
    }

    public function test_bootstrapper_and_trust_verify_have_zero_framework_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $scanned = 0;

        foreach ([$root.'/bootstrapper/src', $root.'/packages/trust/src/Verify'] as $dir) {
            self::assertDirectoryExists($dir);
            foreach (self::phpFiles($dir) as $file) {
                $scanned++;
                $rel = substr($file, strlen($root) + 1);
                $ast = $parser->parse((string) file_get_contents($file));
                if ($ast === null) {
                    continue;
                }
                $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);

                foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
                    $fqcn = $nameNode->toString();
                    if (str_starts_with($fqcn, 'Illuminate\\') || str_starts_with($fqcn, 'Laravel\\')) {
                        $violations[] = "{$rel}:{$nameNode->getStartLine()} -> {$fqcn}";
                    }
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], array_values(array_unique($violations)), 'bootstrapper/src and packages/trust/src/Verify must remain framework-free.');
    }

    public function test_core_packages_have_zero_upward_imports_and_respect_tier1_boundary(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $scanned = [];

        $coreDirs = glob($root.'/core/*', GLOB_ONLYDIR);
        foreach ($coreDirs !== false ? $coreDirs : [] as $dir) {
            $pkg = basename($dir);
            $src = $dir.'/src';
            if (! is_dir($src)) {
                continue;
            }
            $scanned[] = $pkg;

            foreach (self::phpFiles($src) as $file) {
                $rel = substr($file, strlen($root) + 1);
                $source = (string) file_get_contents($file);
                array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, self::FORBIDDEN_TIER1_CORE_PREFIXES));
            }
        }

        sort($scanned);
        $expected = self::EXPECTED_TIER1_CORE_PACKAGES;
        sort($expected);
        self::assertSame($expected, $scanned, 'core/* must contain exactly the 17 target CoreX packages.');
        self::assertSame([], array_values(array_unique($violations)), 'core/* packages must not import FlexCMS\\*, FlexStore\\*, FlexChat\\*, App\\*, or Studio\\*.');
    }

    public function test_core_boundary_guard_rejects_upward_imports(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $samples = [
            'FlexCMS\\Content\\Document',
            'FlexStore\\Core\\Order',
            'FlexChat\\Room',
            'App\\Models\\User',
        ];

        foreach ($samples as $fqcn) {
            $source = "<?php\nuse {$fqcn};\nfinal class Bad { public function x(): void { new \\{$fqcn}(); } }\n";
            $violations = self::findForbiddenImports($parser, $finder, $source, 'synthetic.php', self::FORBIDDEN_TIER1_CORE_PREFIXES);
            self::assertNotEmpty($violations, "Expected Tier-1 boundary guard to reject {$fqcn}.");
        }
    }

    public function test_extra_vendors_have_zero_platform_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $patterns = [
            $root.'/extra/vendors/*/packages/*/src',
            $root.'/extra/vendors/tenant/php/*/src',
        ];

        $scannedDirs = 0;
        foreach ($patterns as $pattern) {
            $dirs = glob($pattern, GLOB_ONLYDIR);
            foreach ($dirs !== false ? $dirs : [] as $src) {
                $scannedDirs++;
                foreach (self::phpFiles($src) as $file) {
                    $rel = substr($file, strlen($root) + 1);
                    $source = (string) file_get_contents($file);
                    array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, self::FORBIDDEN_VENDOR_PREFIXES));
                }
            }
        }

        self::assertGreaterThan(0, $scannedDirs, 'Expected read-only vendor source directories to be scanned.');
        self::assertSame([], array_values(array_unique($violations)), 'extra/vendors/* must not import CoreX\\*, FlexCMS\\*, FlexStore\\*, FlexChat\\*, or App\\*.');
    }

    public function test_migrate_package_has_zero_corex_import_export_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $src = $root.'/packages/migrate/src';
        self::assertDirectoryExists($src);

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $forbidden = ['CoreX\\ImportExport\\'];
        $violations = [];
        $files = self::phpFiles($src);
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $rel = substr($file, strlen($root) + 1);
            $source = (string) file_get_contents($file);
            array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, $forbidden));
        }

        self::assertSame([], array_values(array_unique($violations)), 'packages/migrate must never import CoreX\\ImportExport\\*.');

        $synthetic = "<?php\nuse CoreX\\ImportExport\\Importer;\nfinal class Bad { public function x(): void { new \\CoreX\\ImportExport\\Importer(); } }\n";
        self::assertNotEmpty(self::findForbiddenImports($parser, $finder, $synthetic, 'synthetic.php', $forbidden));
    }

    /**
     * @param  list<string>  $forbiddenPrefixes
     * @return list<string>
     */
    private static function findForbiddenImports(
        Parser $parser,
        NodeFinder $finder,
        string $source,
        string $label,
        array $forbiddenPrefixes,
    ): array {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
            $fqcn = $nameNode->toString();
            foreach ($forbiddenPrefixes as $prefix) {
                if (str_starts_with($fqcn, $prefix)) {
                    $violations[] = "{$label}:{$nameNode->getStartLine()} -> {$fqcn}";
                    break;
                }
            }
        }

        return $violations;
    }

    private static function ownerOf(string $fqcn): ?string
    {
        foreach (self::NAMESPACE_OWNERS as $prefix => $owner) {
            if (str_starts_with($fqcn, $prefix)) {
                return $owner;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @param  array<string, array<string, true>>  $graph
     * @return list<string>
     */
    private static function findCycles(array $graph): array
    {
        $cycles = [];
        $state = []; // 0 = unvisited, 1 = visiting, 2 = done
        $stack = [];

        $dfs = static function (string $node) use (&$dfs, &$graph, &$state, &$stack, &$cycles): void {
            $state[$node] = 1;
            $stack[] = $node;
            foreach (array_keys($graph[$node] ?? []) as $next) {
                if (($state[$next] ?? 0) === 1) {
                    $idx = array_search($next, $stack, true);
                    $cycle = array_slice($stack, $idx !== false ? $idx : 0);
                    $cycle[] = $next;
                    $cycles[] = implode(' -> ', $cycle);
                } elseif (($state[$next] ?? 0) === 0) {
                    $dfs($next);
                }
            }
            array_pop($stack);
            $state[$node] = 2;
        };

        $nodes = array_keys($graph);
        sort($nodes);
        foreach ($nodes as $node) {
            if (($state[$node] ?? 0) === 0) {
                $dfs($node);
            }
        }

        return array_values(array_unique($cycles));
    }
}
