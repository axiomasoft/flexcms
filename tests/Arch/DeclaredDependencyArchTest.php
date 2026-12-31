<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Ensures every cross-package Flex\* import across `core/*` and `packages/*`
 * is explicitly declared in that package's `composer.json` (`require` or `suggest`).
 */
final class DeclaredDependencyArchTest extends TestCase
{
    public function test_all_cross_package_flex_imports_are_declared_in_composer_json(): void
    {
        $root = dirname(__DIR__, 2);
        $owners = [];
        $manifests = [];

        foreach (['core/*/composer.json', 'packages/*/composer.json'] as $pattern) {
            $files = glob($root.'/'.$pattern);
            foreach ($files !== false ? $files : [] as $composerPath) {
                $decoded = json_decode((string) file_get_contents($composerPath), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    continue;
                }
                $pkgName = $decoded['name'] ?? null;
                if (! is_string($pkgName) || $pkgName === '') {
                    continue;
                }

                $declared = [];
                foreach (['require', 'suggest'] as $section) {
                    $map = $decoded[$section] ?? [];
                    if (is_array($map)) {
                        foreach (array_keys($map) as $dep) {
                            if (is_string($dep) && $dep !== '') {
                                $declared[$dep] = true;
                            }
                        }
                    }
                }

                $manifests[$pkgName] = [
                    'dir' => dirname($composerPath),
                    'declared' => $declared,
                ];

                $psr4 = $decoded['autoload']['psr-4'] ?? [];
                if (is_array($psr4)) {
                    foreach (array_keys($psr4) as $prefix) {
                        if (is_string($prefix) && $prefix !== '') {
                            $owners[$prefix] = $pkgName;
                        }
                    }
                }
            }
        }

        uksort($owners, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];

        foreach ($manifests as $pkgName => $info) {
            $src = $info['dir'].'/src';
            if (! is_dir($src)) {
                continue;
            }
            foreach (self::phpFiles($src) as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                $ast = $parser->parse((string) file_get_contents($file));
                if ($ast === null) {
                    continue;
                }
                $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
                foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
                    $fqcn = $nameNode->toString();
                    if (! str_starts_with($fqcn, 'Flex\\')) {
                        continue;
                    }
                    $owner = self::ownerOf($fqcn, $owners);
                    if ($owner === null || $owner === $pkgName) {
                        continue;
                    }
                    if (! isset($info['declared'][$owner])) {
                        $violations[] = "{$rel}:{$nameNode->getStartLine()} imports {$fqcn} ({$owner}) not declared in {$pkgName} composer.json";
                    }
                }
            }
        }

        sort($violations);
        self::assertSame([], array_values(array_unique($violations)), 'All cross-package Flex\\* imports must be declared in require or suggest.');
    }

    /** @param array<string, string> $owners */
    private static function ownerOf(string $fqcn, array $owners): ?string
    {
        foreach ($owners as $prefix => $owner) {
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
}
