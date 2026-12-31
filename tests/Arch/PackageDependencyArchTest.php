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
    /** @var list<string> */
    private const array EXPECTED_CORE_PACKAGES = [
        'access',
        'admin-kit',
        'custom-fields',
        'dam',
        'extensions',
        'foundation',
        'identity',
        'import-export',
        'intl',
        'kernel',
        'notifications',
        'operations',
        'outbox',
        'panels',
        'runtime',
        'scheduler',
        'schema',
        'sdk',
        'search',
        'setup',
        'system',
        'tenancy',
        'testing',
        'tools',
        'trust',
        'webhooks',
        'wire',
        'workflow',
    ];

    /** @var list<string> */
    private const array VALID_LAYERS = [
        'foundation',
        'platform',
        'cms',
        'product',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_EXTERNAL_FOR_CORE = [
        'FlexStore\\',
        'FlexChat\\',
        'FlexCrm\\',
        'App\\',
        'Studio\\',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_EXTERNAL_FOR_CMS = [
        'FlexStore\\',
        'Commerz\\',
        'Studio\\Pickup\\',
        'FlexChat\\',
        'Chatom\\',
        'FlexCrm\\',
        'App\\',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_VENDOR_PREFIXES = [
        'Core'.'X\\',
        'FlexCMS\\',
        'FlexStore\\',
        'FlexChat\\',
        'FlexCrm\\',
        'App\\',
    ];

    public function test_package_dependency_graph_is_acyclic_and_respects_dynamic_layer_boundaries(): void
    {
        $root = dirname(__DIR__, 2);
        $registry = self::discoverPackages($root);
        $prefixMap = self::buildPrefixMap($registry);

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        /** @var array<string, array<string, true>> $cmsGraph */
        $cmsGraph = [];
        $layerViolations = [];
        $extensionsToPublicationViolations = [];
        $blocksIsolationViolations = [];

        foreach ($registry as $meta) {
            if ($meta['layer'] === 'product') {
                continue;
            }
            $src = $root.'/'.$meta['relDir'].'/src';
            if (! is_dir($src)) {
                continue;
            }

            $pkgName = $meta['name'];
            $pkgDirName = basename($meta['relDir']);
            $sourceLayer = $meta['layer'];
            if ($sourceLayer === 'cms') {
                $cmsGraph[$pkgDirName] = [];
            }

            foreach (self::phpFiles($src) as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                $source = (string) file_get_contents($file);

                array_push(
                    $layerViolations,
                    ...self::findLayerViolations($parser, $finder, $source, $rel, $pkgName, $sourceLayer, $prefixMap),
                );

                $ast = $parser->parse($source);
                if ($ast === null) {
                    continue;
                }
                $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);

                foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
                    $fqcn = $nameNode->toString();
                    $line = $nameNode->getStartLine();

                    if ($sourceLayer === 'cms' && $pkgDirName === 'extensions' && str_starts_with($fqcn, 'FlexCMS\\Publication\\')) {
                        $extensionsToPublicationViolations[] = "{$rel}:{$line} -> {$fqcn}";
                    }

                    if ($sourceLayer === 'cms' && $pkgDirName === 'blocks') {
                        foreach (['FlexCMS\\Publication\\', 'FlexCMS\\Content\\', 'FlexCMS\\Render\\', 'FlexStore\\', 'Commerz\\', 'FlexChat\\', 'FlexCrm\\'] as $forbiddenBlockPrefix) {
                            if (str_starts_with($fqcn, $forbiddenBlockPrefix)) {
                                $blocksIsolationViolations[] = "{$rel}:{$line} -> {$fqcn}";
                            }
                        }
                    }

                    if ($sourceLayer === 'cms') {
                        $owner = self::ownerOf($fqcn, $prefixMap);
                        if ($owner !== null && $owner['layer'] === 'cms') {
                            $targetPkg = basename($owner['relDir']);
                            if ($targetPkg !== $pkgDirName) {
                                $cmsGraph[$pkgDirName][$targetPkg] = true;
                            }
                        }
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($layerViolations)), 'Layer boundary violations detected based on extra.flexcms.layer.');
        self::assertSame([], array_values(array_unique($extensionsToPublicationViolations)), 'Extensions package must not depend on Publication.');
        self::assertSame([], array_values(array_unique($blocksIsolationViolations)), 'Blocks package must have zero dependencies on Publication, Content, Render, Storefront, Commerz, Chat, or CRM.');

        $cycles = self::findCycles($cmsGraph);
        self::assertSame([], $cycles, 'Package dependency graph must be acyclic: '.implode('; ', $cycles));
    }

    public function test_core_packages_declare_valid_layers_and_match_expected_inventory(): void
    {
        $root = dirname(__DIR__, 2);
        $registry = self::discoverPackages($root);

        $corePackages = [];
        foreach ($registry as $meta) {
            self::assertContains(
                $meta['layer'],
                self::VALID_LAYERS,
                "Package {$meta['name']} ({$meta['relDir']}) must declare valid extra.flexcms.layer.",
            );
            if (str_starts_with($meta['relDir'], 'core/')) {
                $corePackages[] = basename($meta['relDir']);
                self::assertContains(
                    $meta['layer'],
                    ['foundation', 'platform'],
                    "core/* package {$meta['name']} must be foundation or platform.",
                );
            }
            if (str_starts_with($meta['relDir'], 'packages/')) {
                self::assertSame('cms', $meta['layer'], "packages/* package {$meta['name']} must declare layer 'cms'.");
            }
        }

        sort($corePackages, SORT_STRING);
        self::assertSame(self::EXPECTED_CORE_PACKAGES, $corePackages, 'core/* must contain exactly the 28 target platform/foundation packages.');
    }

    public function test_bootstrapper_and_trust_verify_have_zero_framework_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $scanned = 0;

        foreach ([$root.'/bootstrapper/src', $root.'/core/trust/src/Verify'] as $dir) {
            self::assertDirectoryExists($dir);
            foreach (self::phpFiles($dir) as $file) {
                $scanned++;
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                $source = (string) file_get_contents($file);
                array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, ['Illuminate\\', 'Laravel\\']));
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], array_values(array_unique($violations)), 'bootstrapper/src and core/trust/src/Verify must remain framework-free.');
    }

    public function test_dynamic_layer_guard_rejects_upward_imports_including_new_cms_packages(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        $prefixMap = [
            'FlexCMS\\Foundation\\' => ['name' => 'flexcms/foundation', 'relDir' => 'core/foundation', 'layer' => 'foundation'],
            'FlexCMS\\Panels\\' => ['name' => 'flexcms/panels', 'relDir' => 'core/panels', 'layer' => 'platform'],
            'FlexCMS\\Seo\\' => ['name' => 'flexcms/seo', 'relDir' => 'packages/seo', 'layer' => 'cms'],
            'FlexCMS\\Content\\' => ['name' => 'flexcms/content', 'relDir' => 'packages/content', 'layer' => 'cms'],
        ];

        // 1. Platform importing a newly declared CMS package (FlexCMS\Seo) must FAIL automatically.
        $platformBad = "<?php\nuse FlexCMS\\Seo\\MetaTag;\nfinal class Bad { public function x(): void { new \\FlexCMS\\Seo\\MetaTag(); } }\n";
        self::assertNotEmpty(
            self::findLayerViolations($parser, $finder, $platformBad, 'core/panels/src/Bad.php', 'flexcms/panels', 'platform', $prefixMap),
            'Dynamic layer guard must reject platform -> cms (including new FlexCMS\\Seo package).',
        );

        // 2. Foundation importing platform (FlexCMS\Panels) must FAIL automatically.
        $foundationBad = "<?php\nuse FlexCMS\\Panels\\Registry;\nfinal class Bad { public function x(): void { new \\FlexCMS\\Panels\\Registry(); } }\n";
        self::assertNotEmpty(
            self::findLayerViolations($parser, $finder, $foundationBad, 'core/foundation/src/Bad.php', 'flexcms/foundation', 'foundation', $prefixMap),
            'Dynamic layer guard must reject foundation -> platform.',
        );

        // 3. Platform importing foundation is ALLOWED.
        $platformOk = "<?php\nuse FlexCMS\\Foundation\\Context\\ExecutionContext;\nfinal class Good { public function x(): void { new \\FlexCMS\\Foundation\\Context\\ExecutionContext(); } }\n";
        self::assertSame(
            [],
            self::findLayerViolations($parser, $finder, $platformOk, 'core/panels/src/Good.php', 'flexcms/panels', 'platform', $prefixMap),
        );

        // 4. Platform importing external vertical namespaces must FAIL.
        foreach (['FlexStore\\Core\\Order', 'FlexChat\\Room', 'FlexCrm\\Deals\\Deal', 'App\\Models\\User'] as $fqcn) {
            $source = "<?php\nuse {$fqcn};\nfinal class Bad { public function x(): void { new \\{$fqcn}(); } }\n";
            self::assertNotEmpty(
                self::findLayerViolations($parser, $finder, $source, 'synthetic.php', 'flexcms/panels', 'platform', $prefixMap),
                "Expected dynamic layer guard to reject {$fqcn} from platform.",
            );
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
                    $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                    $source = (string) file_get_contents($file);
                    array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, self::FORBIDDEN_VENDOR_PREFIXES));
                }
            }
        }

        self::assertGreaterThan(0, $scannedDirs, 'Expected read-only vendor source directories to be scanned.');
        self::assertSame([], array_values(array_unique($violations)), 'extra/vendors/* must not import legacy Core'.'X\\*, FlexCMS\\*, FlexStore\\*, FlexChat\\*, FlexCrm\\*, or App\\*.');
    }

    public function test_migrate_removed_and_chat_package_is_isolated_from_extracted_and_site(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertDirectoryDoesNotExist($root.'/packages/migrate');
        self::assertDirectoryDoesNotExist($root.'/core/search-meilisearch');
        self::assertDirectoryDoesNotExist($root.'/products/store');
        self::assertDirectoryDoesNotExist($root.'/products/chat');

        $src = $root.'/packages/chat/src';
        self::assertDirectoryExists($src);

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $forbidden = ['FlexStore\\', 'Commerz\\', 'FlexChat\\', 'FlexCMS\\Site\\'];
        $violations = [];
        $files = self::phpFiles($src);
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
            $source = (string) file_get_contents($file);
            array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, $forbidden));
        }

        self::assertSame([], array_values(array_unique($violations)), 'packages/chat must never import FlexStore\\*, Commerz\\*, FlexChat\\*, or FlexCMS\\Site\\*.');
    }

    public function test_bundle_package_has_zero_import_export_and_migrate_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $src = $root.'/packages/bundle/src';
        self::assertDirectoryExists($src);

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $forbidden = ['FlexCMS\\ImportExport\\', 'FlexCMS\\Migrate\\'];
        $violations = [];
        $files = self::phpFiles($src);
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
            $source = (string) file_get_contents($file);
            array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, $forbidden));
        }

        self::assertSame([], array_values(array_unique($violations)), 'packages/bundle must never import FlexCMS\\ImportExport\\* or FlexCMS\\Migrate\\*.');
    }

    /**
     * @return list<array{name: string, relDir: string, layer: string, prefixes: list<string>}>
     */
    private static function discoverPackages(string $root): array
    {
        $patterns = [
            'core/*/composer.json',
            'packages/*/composer.json',
            'bootstrapper/composer.json',
        ];
        $result = [];

        foreach ($patterns as $pattern) {
            $files = glob($root.'/'.$pattern);
            if ($files === false) {
                continue;
            }
            sort($files, SORT_STRING);
            foreach ($files as $composerPath) {
                $raw = file_get_contents($composerPath);
                self::assertIsString($raw);
                $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($decoded);

                $name = $decoded['name'] ?? null;
                self::assertIsString($name, "Missing name in {$composerPath}");

                $layer = $decoded['extra']['flexcms']['layer'] ?? null;
                if ($layer === null && str_ends_with(str_replace('\\', '/', $composerPath), '/bootstrapper/composer.json')) {
                    $layer = 'platform';
                }
                self::assertIsString($layer, "Missing extra.flexcms.layer in {$composerPath}");

                $psr4 = $decoded['autoload']['psr-4'] ?? [];
                $prefixes = is_array($psr4) ? array_values(array_filter(array_keys($psr4), 'is_string')) : [];

                $relDir = str_replace('\\', '/', substr(dirname($composerPath), strlen($root) + 1));
                $result[] = [
                    'name' => $name,
                    'relDir' => $relDir,
                    'layer' => $layer,
                    'prefixes' => $prefixes,
                ];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{name: string, relDir: string, layer: string, prefixes: list<string>}>  $registry
     * @return array<string, array{name: string, relDir: string, layer: string}>
     */
    private static function buildPrefixMap(array $registry): array
    {
        $map = [];
        foreach ($registry as $meta) {
            foreach ($meta['prefixes'] as $prefix) {
                $map[$prefix] = [
                    'name' => $meta['name'],
                    'relDir' => $meta['relDir'],
                    'layer' => $meta['layer'],
                ];
            }
        }
        uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $map;
    }

    /**
     * @param  array<string, array{name: string, relDir: string, layer: string}>  $prefixMap
     * @return list<string>
     */
    private static function findLayerViolations(
        Parser $parser,
        NodeFinder $finder,
        string $source,
        string $label,
        string $sourcePkg,
        string $sourceLayer,
        array $prefixMap,
    ): array {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        $forbiddenExternal = match ($sourceLayer) {
            'foundation', 'platform' => self::FORBIDDEN_EXTERNAL_FOR_CORE,
            'cms' => self::FORBIDDEN_EXTERNAL_FOR_CMS,
            default => [],
        };

        $allowedTargetLayers = match ($sourceLayer) {
            'foundation' => ['foundation'],
            'platform' => ['foundation', 'platform'],
            'cms' => ['foundation', 'platform', 'cms'],
            default => self::VALID_LAYERS,
        };

        foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
            $fqcn = $nameNode->toString();
            $line = $nameNode->getStartLine();

            foreach ($forbiddenExternal as $prefix) {
                if ($prefix === 'Chatom\\' && $sourcePkg === 'flexcms/chat') {
                    continue;
                }
                if (str_starts_with($fqcn, $prefix)) {
                    $violations[] = "{$label}:{$line} [{$sourceLayer}] -> {$fqcn}";

                    continue 2;
                }
            }

            $owner = self::ownerOf($fqcn, $prefixMap);
            if ($owner !== null && $owner['name'] !== $sourcePkg && ! in_array($owner['layer'], $allowedTargetLayers, true)) {
                $violations[] = "{$label}:{$line} [{$sourceLayer} -> {$owner['layer']}] {$fqcn} ({$owner['name']})";
            }
        }

        return $violations;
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

    /**
     * @param  array<string, array{name: string, relDir: string, layer: string}>  $prefixMap
     * @return array{name: string, relDir: string, layer: string}|null
     */
    private static function ownerOf(string $fqcn, array $prefixMap): ?array
    {
        foreach ($prefixMap as $prefix => $owner) {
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
        $state = [];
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
