<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ZeroArchAllowlistTest extends TestCase
{
    /** @var list<string> */
    private const array ALLOWED_READ_ONLY_TABLES = [
        'mod_modules',
        'corex_scope_routes',
        'corex_scope_tickets',
    ];

    /** @var list<string> */
    private const array WRITE_METHODS = [
        'insert',
        'insertgetid',
        'insertorignore',
        'update',
        'upsert',
        'delete',
        'truncate',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_AUTH_BYPASSES = [
        'enforce(false)',
        'isAdminBypass',
        'overrideAccess',
        'MatrixPanel',
    ];

    public function test_app_allowlist_is_empty_and_read_only_allowlist_is_strictly_bootstrap_scoped(): void
    {
        $root = dirname(__DIR__, 2);

        $internalRef = new ReflectionClass(InternalEncapsulationArchTest::class);
        $appAllowlist = $internalRef->getConstant('APP_ALLOWLIST');
        self::assertSame([], $appAllowlist, 'InternalEncapsulationArchTest::APP_ALLOWLIST must be empty in P12.');

        $ownershipRef = new ReflectionClass(TableOwnershipArchTest::class);
        $readOnly = $ownershipRef->getConstant('READ_ONLY_ALLOWLIST');
        self::assertIsArray($readOnly);

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        foreach ($readOnly as $relPath => $tables) {
            self::assertIsString($relPath);
            self::assertIsArray($tables);
            self::assertTrue(
                str_starts_with($relPath, 'packages/setup/src/') || str_starts_with($relPath, 'packages/system/src/Recovery/'),
                "READ_ONLY_ALLOWLIST entry '{$relPath}' must be restricted to setup bootstrap or system recovery.",
            );
            $absPath = $root.'/'.$relPath;
            self::assertFileExists($absPath, "Allowlisted file missing: {$relPath}");

            foreach ($tables as $table) {
                self::assertIsString($table);
                self::assertContains($table, self::ALLOWED_READ_ONLY_TABLES, "Unexpected allowlisted table '{$table}' in {$relPath}.");
            }

            // AST check: no write mutations on any allowlisted table.
            $ast = $parser->parse((string) file_get_contents($absPath));
            self::assertNotNull($ast);
            $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);

            foreach ($finder->findInstanceOf($nodes, Node\Expr\MethodCall::class) as $call) {
                if (! $call->name instanceof Node\Identifier) {
                    continue;
                }
                if (! in_array(strtolower($call->name->toString()), self::WRITE_METHODS, true)) {
                    continue;
                }
                $cursor = $call->var;
                while ($cursor instanceof Node\Expr\MethodCall) {
                    if ($cursor->name instanceof Node\Identifier
                        && $cursor->name->toString() === 'table'
                        && isset($cursor->args[0])
                        && $cursor->args[0] instanceof Node\Arg
                        && $cursor->args[0]->value instanceof Node\Scalar\String_
                        && in_array($cursor->args[0]->value->value, $tables, true)) {
                        self::fail("Write mutation '{$call->name->toString()}' on read-only allowlisted table '{$cursor->args[0]->value->value}' in {$relPath}:{$call->getStartLine()}");
                    }
                    $cursor = $cursor->var;
                }
            }
        }
    }

    public function test_arch_suite_has_zero_extra_allowlists_and_zero_skipped_tests(): void
    {
        $archDir = __DIR__;
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];

        $files = glob($archDir.'/*.php');
        self::assertIsArray($files);
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $base = basename($file);
            $ast = $parser->parse((string) file_get_contents($file));
            if ($ast === null) {
                continue;
            }
            $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);

            foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassConst::class) as $constStmt) {
                foreach ($constStmt->consts as $const) {
                    $name = $const->name->toString();
                    if ($base === 'TableOwnershipArchTest.php' && $name === 'READ_ONLY_ALLOWLIST') {
                        continue;
                    }
                    if ($base === 'InternalEncapsulationArchTest.php' && $name === 'APP_ALLOWLIST') {
                        continue;
                    }
                    if ((str_contains(strtoupper($name), 'ALLOWLIST') || str_contains(strtoupper($name), 'WHITELIST'))
                        && $const->value instanceof Node\Expr\Array_
                        && $const->value->items !== []) {
                        $violations[] = "{$base}:{$const->getStartLine()} non-empty {$name}";
                    }
                }
            }

            foreach ($finder->findInstanceOf($nodes, Node\Expr\MethodCall::class) as $call) {
                if ($call->name instanceof Node\Identifier
                    && in_array(strtolower($call->name->toString()), ['marktestskipped', 'marktestincomplete'], true)) {
                    $violations[] = "{$base}:{$call->getStartLine()} calls {$call->name->toString()}()";
                }
            }
        }

        self::assertSame([], $violations, 'tests/Arch/* must have zero extra allowlists and zero skipped tests.');
    }

    public function test_source_trees_have_zero_adr012_auth_bypass_symbols(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];
        $scanned = 0;

        foreach (['app', 'core', 'packages', 'products'] as $dir) {
            $abs = $root.'/'.$dir;
            if (! is_dir($abs)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (str_contains($rel, '/tests/') || str_contains($rel, '/Fixtures/')) {
                    continue;
                }
                $scanned++;
                $content = (string) file_get_contents($file->getPathname());
                foreach (self::FORBIDDEN_AUTH_BYPASSES as $symbol) {
                    if (str_contains($content, $symbol)) {
                        $violations[] = "{$rel} contains forbidden bypass '{$symbol}'";
                    }
                }
            }
        }

        self::assertGreaterThan(100, $scanned);
        self::assertSame([], $violations, 'ADR-012 #7 forbidden auth bypass symbols detected.');
    }
}
