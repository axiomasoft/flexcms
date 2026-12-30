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

final class NoAutoMigrationsArchTest extends TestCase
{
    /** @var list<string> */
    private const array DDL_METHODS = ['create', 'table', 'drop', 'dropifexists'];

    public function test_no_runtime_auto_migrations_or_ddl_outside_migrations(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];

        $scanDirs = [];
        if (is_dir($root.'/app')) {
            $scanDirs[] = $root.'/app';
        }
        foreach (['core/*/src', 'packages/*/src', 'products/*/src', 'products/store/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            if ($dirs !== false) {
                array_push($scanDirs, ...$dirs);
            }
        }

        $scannedFiles = 0;
        foreach ($scanDirs as $dir) {
            foreach (self::phpFiles($dir) as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                if (str_contains($rel, '/database/migrations/') || str_starts_with($rel, 'core/schema/src/')) {
                    continue;
                }
                $scannedFiles++;
                $source = (string) file_get_contents($file);
                array_push($violations, ...self::findViolations($parser, $finder, $source, $rel));
            }
        }

        self::assertGreaterThan(0, $scannedFiles, 'Expected source files to be scanned for auto-migrations.');
        self::assertSame([], array_values(array_unique($violations)), 'Runtime loadMigrationsFrom() and Schema DDL calls are forbidden outside migrations.');
    }

    public function test_rejects_load_migrations_from_and_schema_ddl(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        $v1 = self::findViolations($parser, $finder, "<?php\n\$this->loadMigrationsFrom(__DIR__.'/../database/migrations');\n", 'a.php');
        self::assertNotEmpty($v1, 'Expected loadMigrationsFrom() to be rejected.');

        $v2 = self::findViolations($parser, $finder, "<?php\n\\Illuminate\\Support\\Facades\\Schema::create('tmp', fn () => null);\n", 'b.php');
        self::assertNotEmpty($v2, 'Expected Schema::create() to be rejected.');
    }

    /** @return list<string> */
    private static function findViolations(Parser $parser, NodeFinder $finder, string $source, string $label): array
    {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        foreach ($finder->findInstanceOf($nodes, Node\Expr\MethodCall::class) as $call) {
            if ($call->name instanceof Node\Identifier && strtolower($call->name->toString()) === 'loadmigrationsfrom') {
                $violations[] = "{$label}:{$call->getStartLine()} -> loadMigrationsFrom()";
            }
        }

        foreach ($finder->findInstanceOf($nodes, Node\Expr\StaticCall::class) as $call) {
            if (! $call->class instanceof Node\Name\FullyQualified || ! $call->name instanceof Node\Identifier) {
                continue;
            }
            if ($call->class->toString() === 'Illuminate\\Support\\Facades\\Schema'
                && in_array(strtolower($call->name->toString()), self::DDL_METHODS, true)) {
                $violations[] = "{$label}:{$call->getStartLine()} -> Schema::{$call->name->toString()}()";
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
