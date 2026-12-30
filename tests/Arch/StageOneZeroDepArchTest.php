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

final class StageOneZeroDepArchTest extends TestCase
{
    /** @var list<string> */
    private const array FORBIDDEN_PREFIXES = [
        'Illuminate\\',
        'Laravel\\',
        'Packman\\',
        'Filament\\',
        'Livewire\\',
        'AzGuard\\',
        'Vaulter\\',
        'Commerz\\',
        'FlexCMS\\',
        'FlexStore\\',
        'App\\',
    ];

    /** @var list<string> */
    private const array ALLOWED_STAGE1_PREFIXES = [
        'FlexCMS\\Bootstrapper\\',
        'FlexCMS\\Trust\\Clients\\',
        'FlexCMS\\Trust\\Verify\\',
    ];

    public function test_bootstrapper_and_trust_verify_have_zero_framework_or_vendor_imports(): void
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
                $source = (string) file_get_contents($file);
                array_push($violations, ...self::findForbiddenImports($parser, $finder, $source, $rel));
            }
        }

        self::assertGreaterThan(20, $scanned, 'Expected Stage-1 bootstrapper and Trust/Verify sources to be scanned.');
        self::assertSame([], array_values(array_unique($violations)), 'ARCH-12: bootstrapper/ and packages/trust/src/Verify/ must have zero framework/vendor imports.');
    }

    public function test_zero_dep_guard_rejects_framework_and_vendor_imports(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        foreach ([
            'Illuminate\\Support\\Facades\\DB',
            'Laravel\\'.'Prompts\\Note',
            'FlexCMS\\Foundation\\'.'CoreServiceProvider',
            'Packman\\Schema\\SchemaSet',
            'FlexCMS\\'.'Site\\Models\\Site',
            'FlexCMS\\'.'System\\Release\\WriteBarrier',
        ] as $fqcn) {
            $source = "<?php\nuse {$fqcn};\nfinal class Bad { public function run(): void { new \\{$fqcn}(); } }\n";
            self::assertNotEmpty(
                self::findForbiddenImports($parser, $finder, $source, 'synthetic.php'),
                "Expected StageOneZeroDepArchTest to reject {$fqcn}.",
            );
        }
    }

    /** @return list<string> */
    private static function findForbiddenImports(Parser $parser, NodeFinder $finder, string $source, string $label): array
    {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
            $fqcn = $nameNode->toString();
            foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                if (str_starts_with($fqcn, $prefix)) {
                    $allowed = false;
                    foreach (self::ALLOWED_STAGE1_PREFIXES as $allowedPrefix) {
                        if (str_starts_with($fqcn, $allowedPrefix)) {
                            $allowed = true;
                            break;
                        }
                    }
                    if (! $allowed) {
                        $violations[] = "{$label}:{$nameNode->getStartLine()} -> {$fqcn}";
                    }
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
