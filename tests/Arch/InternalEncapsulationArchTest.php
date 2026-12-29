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
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];

        $targets = [];
        $packageDirs = glob($root.'/packages/*', GLOB_ONLYDIR);
        foreach ($packageDirs !== false ? $packageDirs : [] as $dir) {
            $targets[basename($dir)] = $dir.'/src';
        }
        $storeDirs = glob($root.'/products/store/*', GLOB_ONLYDIR);
        foreach ($storeDirs !== false ? $storeDirs : [] as $dir) {
            $targets['products/store/'.basename($dir)] = $dir.'/src';
        }
        $targets['products/chat'] = $root.'/products/chat/src';

        foreach ($targets as $pkg => $src) {
            if (! is_dir($src)) {
                continue;
            }
            foreach (self::phpFiles($src) as $file) {
                $rel = substr($file, strlen($root) + 1);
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
                    $owner = self::ownerOf($fqcn);
                    if ($owner !== $pkg) {
                        $label = $owner === null ? 'vendor' : "cross-package ({$owner})";
                        $violations[] = "{$rel}:{$nameNode->getStartLine()} [{$label}] -> {$fqcn}";
                    }
                }
            }
        }

        if (is_dir($root.'/app')) {
            foreach (self::phpFiles($root.'/app') as $file) {
                $rel = substr($file, strlen($root) + 1);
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
}
