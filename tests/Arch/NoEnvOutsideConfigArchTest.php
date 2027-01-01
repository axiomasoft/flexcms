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
        foreach (['core/*/src', 'packages/*/src'] as $pattern) {
            $dirs = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            if ($dirs !== false) {
                array_push($scanDirs, ...$dirs);
            }
        }

        $scannedFiles = 0;
        $bootstrapApp = $root.'/bootstrap/app.php';
        if (is_file($bootstrapApp)) {
            $scannedFiles++;
            array_push($violations, ...self::findConfigurationCalls($parser, $finder, (string) file_get_contents($bootstrapApp), 'bootstrap/app.php'));
        }
        foreach ($scanDirs as $dir) {
            foreach (self::phpFiles($dir) as $file) {
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                if (str_contains($rel, '/config/') || str_starts_with($rel, 'config/')) {
                    continue;
                }
                $scannedFiles++;
                $source = (string) file_get_contents($file);
                array_push($violations, ...self::findConfigurationCalls($parser, $finder, $source, $rel));
            }
        }

        self::assertGreaterThan(0, $scannedFiles, 'Expected source files to be scanned for env() calls.');
        self::assertSame([], array_values(array_unique($violations)), 'Read environment variables in config files and inject typed options into application code.');
    }

    public function test_rejects_env_calls_and_ignores_method_calls(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        self::assertNotEmpty(self::findConfigurationCalls($parser, $finder, "<?php\n\$k = env('APP_KEY');\n", 'a.php'));
        self::assertNotEmpty(self::findConfigurationCalls($parser, $finder, "<?php\n\$u = \\env('DB_URL');\n", 'b.php'));
        self::assertSame([], self::findConfigurationCalls($parser, $finder, "<?php\n\$v = \$obj->env('foo');\n", 'c.php'));
    }

    public function test_rejects_helpers_facades_and_repository_lookups_of_package_options(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $source = <<<'PHP'
        <?php
        use Illuminate\Support\Facades\Config as Options;
        config('flexcms.app_id');
        $config->get('flex-media.scanner');
        $config?->string('runtime.topology');
        Options::getMany(['flex.scope', 'app.url']);
        $request->attributes->get('flex.client_id');
        $database->get('database.default');
        PHP;
        self::assertCount(4, self::findConfigurationCalls($parser, new NodeFinder, $source, 'source.php'));
    }

    /** @return list<string> */
    private static function findConfigurationCalls(Parser $parser, NodeFinder $finder, string $source, string $label): array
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
            $name = strtolower($call->name->toString());
            if (in_array($name, ['env', 'config'], true)) {
                $violations[] = "{$label}:{$call->getStartLine()} -> {$name}()";
            }
        }

        // Package config belongs to typed sections. Framework connections and
        // request attributes have different namespaces and remain boundary data.
        foreach ($finder->findInstanceOf($nodes, Node\Expr\CallLike::class) as $call) {
            if (! ($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall || $call instanceof Node\Expr\StaticCall)
                || ! $call->name instanceof Node\Identifier
                || ! in_array(strtolower($call->name->name), ['get', 'string', 'integer', 'float', 'boolean', 'array', 'getmany'], true)) {
                continue;
            }

            if (! $call instanceof Node\Expr\StaticCall && $call->var instanceof Node\Expr\PropertyFetch
                && $call->var->name instanceof Node\Identifier && $call->var->name->name === 'attributes') {
                continue;
            }

            $argument = $call->args[0] ?? null;
            if (! $argument instanceof Node\Arg) {
                continue;
            }
            $keys = $argument->value instanceof Node\Expr\Array_ ? $argument->value->items : [$argument];
            foreach ($keys as $item) {
                $value = $item->value;
                if ($value instanceof Node\Scalar\String_ && preg_match('/\A(?:flexcms|flex-[a-z-]+|flex|kernel|runtime|publication|settings|topology)(?:\.|\z)/D', $value->value) === 1) {
                    $violations[] = "{$label}:{$call->getStartLine()} -> untyped {$value->value}";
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
