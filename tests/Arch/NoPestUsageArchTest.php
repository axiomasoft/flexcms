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

final class NoPestUsageArchTest extends TestCase
{
    /** @var list<string> */
    private const array PEST_FUNCTIONS = [
        'it',
        'expect',
        'uses',
        'describe',
        'beforeeach',
        'aftereach',
        'test',
    ];

    public function test_monorepo_has_zero_pest_dependencies_or_calls(): void
    {
        $root = dirname(__DIR__, 2);

        $rootComposer = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rootComposer);
        self::assertFalse($rootComposer['config']['allow-plugins']['pestphp/pest-plugin'] ?? null, 'Root composer.json must disable pestphp/pest-plugin.');
        $composerViolations = self::checkComposerManifest($rootComposer, 'composer.json');

        foreach (['core/*/composer.json', 'packages/*/composer.json'] as $pattern) {
            $manifests = glob($root.'/'.$pattern);
            foreach ($manifests !== false ? $manifests : [] as $manifestPath) {
                $data = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($data)) {
                    continue;
                }
                $rel = substr($manifestPath, strlen($root) + 1);
                array_push($composerViolations, ...self::checkComposerManifest($data, $rel));
            }
        }

        self::assertSame([], $composerViolations, 'Pest packages/plugins are forbidden in monorepo composer manifests.');

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $astViolations = [];

        $scanDirs = [];
        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            if ($dirs !== false) {
                array_push($scanDirs, ...$dirs);
            }
        }
        $scanDirs[] = $root.'/tests';

        foreach ($scanDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            foreach (self::phpFiles($dir) as $file) {
                $rel = substr($file, strlen($root) + 1);
                if (str_contains($rel, '/Fixtures/')) {
                    continue;
                }
                $source = (string) file_get_contents($file);
                array_push($astViolations, ...self::findPestUsage($parser, $finder, $source, $rel));
            }
        }

        self::assertSame([], array_values(array_unique($astViolations)), 'Pest DSL calls and Pest\\* imports are forbidden.');
    }

    public function test_rejects_pest_dsl_calls_and_imports(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        $samples = [
            "<?php\nit('works', fn () => expect(true)->toBeTrue());\n",
            "<?php\nuses(\\PHPUnit\\Framework\\TestCase::class);\n",
            "<?php\nuse Pest\\Laravel\\get;\nget('/');\n",
        ];

        foreach ($samples as $idx => $source) {
            $violations = self::findPestUsage($parser, $finder, $source, "sample-{$idx}.php");
            self::assertNotEmpty($violations, "Expected Pest guard to reject sample #{$idx}.");
        }
    }

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private static function checkComposerManifest(array $data, string $label): array
    {
        $violations = [];
        foreach (['require', 'require-dev'] as $section) {
            $deps = $data[$section] ?? [];
            if (! is_array($deps)) {
                continue;
            }
            foreach (array_keys($deps) as $pkg) {
                if (is_string($pkg) && str_starts_with(strtolower($pkg), 'pestphp/')) {
                    $violations[] = "{$label} [{$section}]: {$pkg}";
                }
            }
        }
        $allowPlugins = $data['config']['allow-plugins'] ?? [];
        if (is_array($allowPlugins) && ($allowPlugins['pestphp/pest-plugin'] ?? false) === true) {
            $violations[] = "{$label} [config.allow-plugins]: pestphp/pest-plugin=true";
        }

        return $violations;
    }

    /** @return list<string> */
    private static function findPestUsage(Parser $parser, NodeFinder $finder, string $source, string $label): array
    {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        foreach ($finder->findInstanceOf($nodes, Node\Stmt\UseUse::class) as $useUse) {
            $imported = $useUse->name->toString();
            if (str_starts_with($imported, 'Pest\\')) {
                $violations[] = "{$label}:{$useUse->getStartLine()} -> use {$imported}";
            }
        }

        foreach ($finder->findInstanceOf($nodes, Node\Name\FullyQualified::class) as $nameNode) {
            $fqcn = $nameNode->toString();
            if (str_starts_with($fqcn, 'Pest\\')) {
                $violations[] = "{$label}:{$nameNode->getStartLine()} -> {$fqcn}";
            }
        }

        foreach ($finder->findInstanceOf($nodes, Node\Expr\FuncCall::class) as $call) {
            if (! $call->name instanceof Node\Name) {
                continue;
            }
            $funcName = strtolower($call->name->getLast());
            if (in_array($funcName, self::PEST_FUNCTIONS, true)) {
                $violations[] = "{$label}:{$call->getStartLine()} -> {$call->name->toString()}()";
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
