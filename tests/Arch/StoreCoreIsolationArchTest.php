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

final class StoreCoreIsolationArchTest extends TestCase
{
    /** @var list<string> */
    private const array FORBIDDEN_PREFIXES = [
        'FlexChat\\',
        'FlexCrm\\',
        'App\\',
        'Studio\\',
    ];

    public function test_store_core_has_zero_cms_or_chat_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $forbidden = array_merge(self::FORBIDDEN_PREFIXES, self::discoverCmsNamespaces($root));
        self::assertNotEmpty($forbidden);

        $src = $root.'/products/store/core/src';
        self::assertDirectoryExists($src, 'products/store/core/src must exist.');

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $files = self::phpFiles($src);
        self::assertNotEmpty($files, 'products/store/core/src must contain PHP source files.');

        foreach ($files as $file) {
            $rel = substr($file, strlen($root) + 1);
            $source = (string) file_get_contents($file);
            array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel, $forbidden));
        }

        self::assertSame([], array_values(array_unique($violations)), 'products/store/core must not import CMS-layer FlexCMS\\*, FlexChat\\*, FlexCrm\\*, Studio\\*, or App\\*.');
    }

    public function test_store_core_guard_rejects_cms_chat_and_app_imports(): void
    {
        $root = dirname(__DIR__, 2);
        $forbidden = array_merge(self::FORBIDDEN_PREFIXES, self::discoverCmsNamespaces($root));
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        foreach (['FlexCMS\\Content\\Document', 'FlexChat\\Room', 'App\\Models\\User'] as $fqcn) {
            $source = "<?php\nuse {$fqcn};\nfinal class Bad { public function run(): void { new \\{$fqcn}(); } }\n";
            $violations = self::findForbiddenImports($parser, $finder, $source, 'synthetic.php', $forbidden);
            self::assertNotEmpty($violations, "Expected StoreCoreIsolationArchTest to reject {$fqcn}.");
        }
    }

    /** @return list<string> */
    private static function discoverCmsNamespaces(string $root): array
    {
        $prefixes = [];
        $files = glob($root.'/packages/*/composer.json');
        foreach ($files !== false ? $files : [] as $composerPath) {
            $decoded = json_decode((string) file_get_contents($composerPath), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded) || (($decoded['extra']['flexcms']['layer'] ?? null) !== 'cms')) {
                continue;
            }
            $psr4 = $decoded['autoload']['psr-4'] ?? [];
            if (is_array($psr4)) {
                foreach (array_keys($psr4) as $prefix) {
                    if (is_string($prefix) && $prefix !== '') {
                        $prefixes[] = $prefix;
                    }
                }
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * @param  list<string>  $forbiddenPrefixes
     * @return list<string>
     */
    private static function findForbiddenImports(Parser $parser, NodeFinder $finder, string $source, string $label, array $forbiddenPrefixes): array
    {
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
