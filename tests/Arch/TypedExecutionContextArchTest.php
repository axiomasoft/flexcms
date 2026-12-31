<?php

declare(strict_types=1);

namespace Tests\Arch;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class TypedExecutionContextArchTest extends TestCase
{
    private const string FORBIDDEN_PARAM_PATTERN = '/^(scope|site|ctx|context|viewer|principal|actor|tenant)$/i';

    /** @var list<string> */
    private const array DELETED_COMPATIBILITY_CLASSES = [
        'Flex\\Publication\\Internal\\ScopeContext',
        'Flex\\Publication\\Internal\\ContentBridge',
        'Flex\\Forms\\Internal\\FormScope',
        'Flex\\Extensions\\Internal\\ExtensionScope',
        'Flex\\Render\\SiteContext',
        'Flex\\Foundation\\Context\\Internal\\SingleAccountResolver',
        'Flex\\Setup\\SetupTenantContextResolver',
    ];

    public function test_no_untyped_object_context_or_viewer_parameters_in_production_code(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];
        $scannedFiles = 0;

        $scanDirs = [];
        if (is_dir($root.'/app')) {
            $scanDirs[] = $root.'/app';
        }
        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            if ($dirs !== false) {
                array_push($scanDirs, ...$dirs);
            }
        }

        foreach ($scanDirs as $dir) {
            foreach (self::phpFiles($dir) as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                $scannedFiles++;
                array_push(
                    $violations,
                    ...self::findUntypedContextParams($parser, $finder, (string) file_get_contents($file), $rel),
                );
            }
        }

        self::assertGreaterThan(0, $scannedFiles, 'Expected production PHP files to be scanned.');
        self::assertSame(
            [],
            array_values(array_unique($violations)),
            'Context and viewer parameters must use typed ExecutionContext / ScopeContext / Principal contracts, never object/?object.',
        );
    }

    public function test_deleted_scope_and_bridge_classes_do_not_exist(): void
    {
        foreach (self::DELETED_COMPATIBILITY_CLASSES as $fqcn) {
            self::assertFalse(
                class_exists($fqcn),
                "Deleted scope/bridge class '{$fqcn}' must not exist.",
            );
        }
    }

    public function test_detector_catches_object_context_and_ignores_typed_context(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        $bad = <<<'PHP'
            <?php
            function a(object $scope, ?object $viewer): void {}
            final class C {
                public function b(object $ctx, ?object $principal): void {}
            }
            PHP;
        $hits = self::findUntypedContextParams($parser, $finder, $bad, 'sample.php');
        self::assertCount(4, $hits);

        $good = <<<'PHP'
            <?php
            function a(\Flex\Foundation\Context\ExecutionContext $scope, ?\Flex\Foundation\Context\Contracts\Principal $viewer, object $payload): void {}
            PHP;
        self::assertSame([], self::findUntypedContextParams($parser, $finder, $good, 'good.php'));
    }

    /** @return list<string> */
    private static function findUntypedContextParams(Parser $parser, NodeFinder $finder, string $source, string $label): array
    {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        foreach ($finder->findInstanceOf($nodes, Node\Param::class) as $param) {
            if (! $param->var instanceof Node\Expr\Variable || ! is_string($param->var->name)) {
                continue;
            }
            if (preg_match(self::FORBIDDEN_PARAM_PATTERN, $param->var->name) !== 1) {
                continue;
            }
            $type = $param->type;
            if ($type instanceof Node\NullableType) {
                $type = $type->type;
            }
            if ($type instanceof Node\Identifier && strtolower($type->toString()) === 'object') {
                $violations[] = "{$label}:{$param->getStartLine()} -> object \${$param->var->name}";
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
