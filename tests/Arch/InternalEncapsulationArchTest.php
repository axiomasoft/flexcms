<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class InternalEncapsulationArchTest extends TestCase
{
    /**
     * Explicit allowlist for host-level `app/` composition files that still wire
     * package-internal classes during transition.
     *
     * @var array<string, list<string>>
     */
    private const array APP_ALLOWLIST = [];

    public function test_zero_cross_package_and_vendor_internal_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $owners = self::discoverNamespaceOwners($root);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];

        $targets = [];
        foreach (['packages/*', 'products/store/*'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            foreach ($dirs !== false ? $dirs : [] as $dir) {
                $rel = str_replace('\\', '/', substr($dir, strlen($root) + 1));
                $targets[$rel] = $dir.'/src';
            }
        }
        $targets['products/chat'] = $root.'/products/chat/src';

        foreach ($targets as $pkg => $src) {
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
                    if (! str_contains($fqcn, '\\Internal\\')) {
                        continue;
                    }
                    $owner = self::ownerOf($fqcn, $owners);
                    if ($owner !== $pkg) {
                        $label = $owner === null ? 'vendor' : "cross-package ({$owner})";
                        $violations[] = "{$rel}:{$nameNode->getStartLine()} [{$label}] -> {$fqcn}";
                    }
                }
            }
        }

        if (is_dir($root.'/app')) {
            foreach (self::phpFiles($root.'/app') as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                $ast = $parser->parse((string) file_get_contents($file));
                if ($ast === null) {
                    continue;
                }
                $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
                foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
                    $fqcn = $nameNode->toString();
                    if (! str_contains($fqcn, '\\Internal\\')) {
                        continue;
                    }
                    /** @var array<string, list<string>> $allowlist */
                    $allowlist = self::APP_ALLOWLIST;
                    $allowed = $allowlist[$rel] ?? [];
                    if (! in_array($fqcn, $allowed, true)) {
                        $violations[] = "{$rel}:{$nameNode->getStartLine()} [app] -> {$fqcn}";
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($violations)), 'Internal namespaces must remain encapsulated.');
    }

    /** @return array<string, string> */
    private static function discoverNamespaceOwners(string $root): array
    {
        $owners = [];
        foreach (['core/*/composer.json', 'packages/*/composer.json', 'products/store/*/composer.json', 'products/chat/composer.json'] as $pattern) {
            $files = glob($root.'/'.$pattern);
            foreach ($files !== false ? $files : [] as $composerPath) {
                $decoded = json_decode((string) file_get_contents($composerPath), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    continue;
                }
                $relDir = str_replace('\\', '/', substr(dirname($composerPath), strlen($root) + 1));
                $psr4 = $decoded['autoload']['psr-4'] ?? [];
                if (is_array($psr4)) {
                    foreach (array_keys($psr4) as $prefix) {
                        if (is_string($prefix) && $prefix !== '') {
                            $owners[$prefix] = $relDir;
                        }
                    }
                }
            }
        }
        uksort($owners, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $owners;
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
