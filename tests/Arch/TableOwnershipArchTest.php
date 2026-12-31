<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class TableOwnershipArchTest extends TestCase
{
    /** @var array<string, string> */
    private const array PREFIX_OWNER = [
        'site_' => 'site',
        'trs_' => 'core/trust',
        'stp_' => 'core/setup',
        'sys_' => 'core/system',
        'rt_' => 'core/runtime',
        'tnt_' => 'core/tenancy',
        'cms_med_' => 'media',
        'cms_' => 'content',
        'pub_' => 'publication',
        'med_' => 'core/dam',
        'scp_' => 'core/foundation',
        'srch_' => 'core/search',
        'xfer_' => 'core/import-export',
        'intl_' => 'core/intl',
        'frm_' => 'forms',
        'ext_' => 'core/extensions',
        'str_' => 'products/store/core',
        'cht_' => 'products/chat',
        'seo_' => 'seo',
        'bnd_' => 'bundle',
        'mig_' => 'migrate',
    ];

    /** @var array<string, string> */
    private const array TABLE_OWNER = [
        'users' => 'core/identity',
        'customers' => 'core/identity',
        'sessions' => 'core/identity',
    ];

    /**
     * Narrow allowlist for legitimate read-only bootstrap, installation verification,
     * and control-plane route introspection files. NEVER add mutation/business files here.
     *
     * @var array<string, list<string>>
     */
    private const array READ_ONLY_ALLOWLIST = [
        // Setup read-only verification of active module row & control-plane scope routing.
        'core/setup/src/RunInstall.php' => ['mod_modules'],
        'core/setup/src/ProvisionRoute.php' => ['scp_routes'],
        'core/setup/src/PlanInstall.php' => ['scp_routes'],
        // System control-plane scope routing & ticket recovery verification.
        'core/system/src/Recovery/RecoverRoute.php' => ['scp_routes', 'scp_tickets'],
    ];

    public function test_package_sources_only_query_owned_tables(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];

        $targets = [];
        foreach (['identity', 'trust', 'setup', 'system', 'extensions'] as $corePkg) {
            $targets['core/'.$corePkg] = $root.'/core/'.$corePkg.'/src';
        }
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

                foreach ($finder->findInstanceOf($nodes, Node\Expr\CallLike::class) as $call) {
                    if (! $call instanceof Node\Expr\StaticCall && ! $call instanceof Node\Expr\MethodCall) {
                        continue;
                    }
                    if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'table') {
                        continue;
                    }
                    // Skip Commerz\Schema\TableNames::table() logical alias resolution ($this->tables->table('...')).
                    if ($call instanceof Node\Expr\MethodCall
                        && $call->var instanceof Node\Expr\PropertyFetch
                        && $call->var->name instanceof Node\Identifier
                        && $call->var->name->toString() === 'tables') {
                        continue;
                    }
                    if (count($call->args) < 1 || ! $call->args[0] instanceof Node\Arg) {
                        continue;
                    }
                    if (! $call->args[0]->value instanceof Node\Scalar\String_) {
                        continue;
                    }
                    $table = (string) preg_replace('/\s+as\s+.*/i', '', trim($call->args[0]->value->value));
                    $owner = self::ownerOfTable($table);

                    if ($owner === $pkg) {
                        continue;
                    }
                    $allowed = self::READ_ONLY_ALLOWLIST[$rel] ?? [];
                    if (in_array($table, $allowed, true)) {
                        continue;
                    }

                    $violations[] = "{$rel}:{$call->getStartLine()} [{$pkg}] queries '{$table}' (owner: {$owner})";
                }
            }
        }

        self::assertSame([], array_values(array_unique($violations)), 'Cross-owner direct SQL is forbidden.');
    }

    public function test_detects_cross_owner_db_and_connection_table_calls(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;

        $samples = [
            "<?php\nuse Illuminate\\Support\\Facades\\DB;\nDB::table('cmz_orders')->get();\n",
            "<?php\n\$conn->table('med_files')->count();\n",
        ];

        foreach ($samples as $idx => $source) {
            $ast = $parser->parse($source);
            self::assertNotNull($ast);
            $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
            $found = [];
            foreach ($finder->findInstanceOf($nodes, Node\Expr\CallLike::class) as $call) {
                if (! $call instanceof Node\Expr\StaticCall && ! $call instanceof Node\Expr\MethodCall) {
                    continue;
                }
                if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'table') {
                    continue;
                }
                if (count($call->args) < 1 || ! $call->args[0] instanceof Node\Arg || ! $call->args[0]->value instanceof Node\Scalar\String_) {
                    continue;
                }
                $table = $call->args[0]->value->value;
                if (self::ownerOfTable($table) !== 'content') {
                    $found[] = $table;
                }
            }
            self::assertNotEmpty($found, "Expected cross-owner SQL sample #{$idx} to be flagged.");
        }
    }

    private static function ownerOfTable(string $table): string
    {
        if (isset(self::TABLE_OWNER[$table])) {
            return self::TABLE_OWNER[$table];
        }
        $prefixes = self::PREFIX_OWNER;
        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($prefixes as $prefix => $owner) {
            if (str_starts_with($table, $prefix)) {
                return $owner;
            }
        }

        return 'platform/other';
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
