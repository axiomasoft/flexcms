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

final class NoEnvOutsideConfigArchTest extends TestCase
{
    public function test_no_env_calls_outside_config_directories(): void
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
        $bootstrapApp = $root.'/bootstrap/app.php';
        if (is_file($bootstrapApp)) {
            $scannedFiles++;
            array_push($violations, ...self::findEnvCalls($parser, $finder, (string) file_get_contents($bootstrapApp), 'bootstrap/app.php'));
        }
        foreach ($scanDirs as $dir) {
            foreach (self::phpFiles($dir) as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                if (str_contains($rel, '/config/') || str_starts_with($rel, 'config/')) {
                    continue;
                }
                $scannedFiles++;
                $source = (string) file_get_contents($file);
                array_push($violations, ...self::findEnvCalls($parser, $finder, $source, $rel));
            }
        }

        self::assertGreaterThan(0, $scannedFiles, 'Expected source files to be scanned for env() calls.');
        self::assertSame([], array_values(array_unique($violations)), 'env() must not be called outside config/*.php.');
    }

    public function test_rejects_env_calls_and_ignores_method_calls(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        self::assertNotEmpty(self::findEnvCalls($parser, $finder, "<?php\n\$k = env('APP_KEY');\n", 'a.php'));
        self::assertNotEmpty(self::findEnvCalls($parser, $finder, "<?php\n\$u = \\env('DB_URL');\n", 'b.php'));
        self::assertSame([], self::findEnvCalls($parser, $finder, "<?php\n\$v = \$obj->env('foo');\n", 'c.php'));
    }

    /** @return list<string> */
    private static function findEnvCalls(Parser $parser, NodeFinder $finder, string $source, string $label): array
    {
        $ast = $parser->parse($source);
        if ($ast === null) {
            return [];
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
        $violations = [];

        foreach ($finder->findInstanceOf($nodes, Node\Expr\FuncCall::class) as $call) {
            if (! $call->name instanceof Node\Name) {
                continue;
            }
            if (strtolower($call->name->toString()) === 'env') {
                $violations[] = "{$label}:{$call->getStartLine()} -> env()";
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
