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
        'sit_' => 'sites',
        'aut_' => 'sites', // CoreX Access tables co-managed by SiteAccessGuard & Sites installation.
        'cms_' => 'content',
        'pub_' => 'publication',
        'mga_' => 'media-publication',
        'frm_' => 'forms',
        'ext_' => 'extensions',
        'dlv_' => 'delivery',
        'str_' => 'storefront',
        'cst_' => 'studio-pickup',
        'cht_' => 'chat',
    ];

    /**
     * Narrow allowlist for legitimate read-only bootstrap, installation verification,
     * and control-plane route introspection files. NEVER add mutation/business files here.
     *
     * @var array<string, list<string>>
     */
    private const array READ_ONLY_ALLOWLIST = [
        // Delivery install preflight/postcondition assertions verifying empty/seeded state.
        'packages/delivery/src/Installation/RunStep.php' => ['aut_direct_grants'],
        'packages/delivery/src/Installation/RunInstall.php' => [
            'sit_sites', 'sit_domains', 'sit_users',
            'aut_role_assignments', 'aut_roles', 'aut_role_matrix',
            'mod_modules',
        ],
        // Delivery control-plane scope routing & ticket recovery verification.
        'packages/delivery/src/Installation/ProvisionRoute.php' => ['corex_scope_routes'],
        'packages/delivery/src/Installation/PlanInstall.php' => ['corex_scope_routes'],
        'packages/delivery/src/Recovery/RecoverRoute.php' => ['corex_scope_routes', 'corex_scope_tickets'],
        // Sites standalone installation marker/receipt checks (keeps Sites DAG root acyclic).
        'packages/sites/src/Context/InstallationMarker.php' => ['dlv_installations'],
        'packages/sites/src/Installation/CreateFirstSite.php' => ['dlv_installations'],
        'packages/sites/src/Installation/UpgradeFirstAdmin.php' => ['dlv_steps'],
        // Logical table alias resolved dynamically by Storefront TableNames::table('outbox_messages').
        'packages/storefront/src/Events/OutboxDispatcher.php' => ['outbox_messages'],
        'packages/storefront/src/Health/ReceiverLagHealthProbe.php' => ['outbox_messages'],
    ];

    public function test_package_sources_only_query_owned_tables(): void
    {
        $root = dirname(__DIR__, 2);
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $violations = [];

        $packageDirs = glob($root.'/packages/*', GLOB_ONLYDIR);
        foreach ($packageDirs !== false ? $packageDirs : [] as $dir) {
            $pkg = basename($dir);
            $src = $dir.'/src';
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
                    if (count($call->args) < 1 || ! $call->args[0] instanceof Node\Arg) {
                        continue;
                    }
                    if (! $call->args[0]->value instanceof Node\Scalar\String_) {
                        continue;
                    }
                    $table = (string) preg_replace('/\s+as\s+.*/i', '', trim($call->args[0]->value->value));
                    $prefix = substr($table, 0, 4);
                    $owner = self::PREFIX_OWNER[$prefix] ?? 'corex/other';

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
