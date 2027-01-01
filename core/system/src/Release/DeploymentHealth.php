<?php

declare(strict_types=1);

namespace Flex\System\Release;

use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\ScopeAuthority;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\ExecutionContextTenantResolver;
use Flex\Schema\Data\SchemaDiff;
use Flex\Setup\Contracts\ProfileRuntimeContext;
use Flex\Setup\Data\DeploymentOptions;
use Flex\Setup\Fpm;
use Flex\Setup\InstallIntent;
use Flex\System\Control\IndependentControlStore;
use Flex\System\Recovery\ReadInstallationMarker;
use Flex\System\Recovery\RecoverRoute;
use Flex\System\Release\Contracts\HealthProbeContributor;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use Throwable;

/** Local status only. Never constructs ReadyEvidence or a recovery decision. */
final readonly class DeploymentHealth
{
    /** @param iterable<HealthProbeContributor> $contributors */
    public function __construct(
        private ProfileRuntimeContext $plan,
        private IndependentControlStore $isolation,
        private WriteBarrier $barrier,
        private DeploymentOptions $deployment,
        private DatabaseManager $database,
        private Kernel $console,
        private ReadInstallationMarker $markers,
        private ExecutionContextTenantResolver $contexts,
        private TenantContextResolver $tenants,
        private ScopeAuthority $authority,
        private PhysicalBindingVerifier $verifier,
        #[Tag(HealthProbeContributor::class)] private iterable $contributors = [],
    ) {}

    public static function workerTitle(string $plan, string $barrier): string
    {
        return 'flexcms-worker-'.PHP_VERSION_ID.'-'.hash('sha256', $plan."\0".$barrier);
    }

    /**
     * @param  array<string, mixed>  $host
     * @return array<string, mixed>
     */
    public function inspect(string $private, array $host, int $worker): array
    {
        $root = dirname($private);
        $tree = base_path();
        $pin = $this->deployment->releaseProfileSha256;
        $file = $root.'/shared/write-barrier.json';
        $blocked = $this->barrier->isWriteBlocked($file);
        $profile = $this->plan->profile();
        $release = $this->plan->release()['id'] ?? '';
        $errors = [];
        $metrics = ['profile' => in_array($profile, ['cms', 'store'], true) ? $profile : 'invalid',
            'blocked' => (int) $blocked, 'php' => PHP_VERSION_ID];
        $check = static function (string $code, callable $probe) use (&$errors): void {
            try {
                if ($probe() === true) {
                    return;
                }
            } catch (Throwable) {
                // Neither exception messages nor input-derived labels belong in the report.
            }
            $errors[] = $code;
        };

        $check('composition', function (): bool {
            $this->plan->assertConsistent();

            return true;
        });
        $check('cli', fn (): bool => $release !== '' && $profile === $host['profile']
            && in_array($profile, ['cms', 'store'], true) && $tree === realpath($root.'/current') && is_link($root.'/current')
            && $this->barrier->resolveBarrierFile() === $file && is_readable(dirname($file)));
        $check('host', static fn (): bool => $host['tree'] === $tree && $release === $host['release'] && $pin === $host['plan']);
        $check('disk', static function () use ($root, $tree, &$metrics): bool {
            $sharedFree = disk_free_space($root.'/shared');
            $treeFree = disk_free_space($tree);
            $metrics['freeMiB'] = ($sharedFree !== false && $treeFree !== false)
                ? (int) (min($sharedFree, $treeFree) / 1048576)
                : 0;

            return $metrics['freeMiB'] >= 128;
        });
        $check('fpm', static function () use ($private, $host, $pin, $blocked): bool {
            [$status, $body] = Fpm::live($private, $host)->request('/_deployment');
            $pool = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

            return $status === 200 && is_array($pool) && $pool['php'] === PHP_VERSION_ID && $pool['pid'] > 0
                && $pool['plan'] === $pin && $pool['barrier'] === (int) $blocked;
        });
        $check('worker', static function () use ($worker, $pin, $file, $tree): bool {
            $proc = "/proc/$worker";
            $cmdline = file_get_contents("$proc/cmdline");
            $status = file_get_contents("$proc/status");

            return $worker > 0 && readlink("$proc/cwd") === $tree && readlink("$proc/exe") === PHP_BINARY
                && $cmdline !== false && $status !== false
                && explode("\0", $cmdline)[0] === self::workerTitle($pin, $file)
                && preg_match('/^State:\s+[RS]/m', $status) === 1;
        });

        $connected = [];
        $topology = null;
        foreach (['pgsql' => 'app', 'control' => 'control'] as $alias => $name) {
            $check($name, function () use ($alias, $name, &$topology, &$connected): bool {
                $db = $this->database->connection($alias);
                $db->beginTransaction();
                $connected[] = $alias;
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $db->statement("SET LOCAL statement_timeout = '5s'");
                if ($name === 'app') {
                    $topology = $this->isolation->application($db);
                } else {
                    $deployment = $this->isolation->topology()['deploymentId'];
                    $this->isolation->verify($db, $deployment);
                }

                return (bool) $db->scalar("select current_setting('server_version_num')::int / 10000 = 17 and not pg_is_in_recovery()");
            });
        }
        try {
            if (array_intersect($errors, ['app', 'control']) === [] && is_array($topology)) {
                $check('schema', function () use ($topology, $profile, $release, &$metrics): bool {
                    foreach (['pgsql' => 'app', 'control' => 'control'] as $alias => $name) {
                        $code = $this->console->call('flexcms:schema', ['--mode' => 'compare', '--connection' => $alias,
                            '--database' => $topology[$name]['database'], '--profile' => $profile, '--release' => $release, '--json' => true]);
                        $diff = json_decode($this->console->output(), true, flags: JSON_THROW_ON_ERROR);
                        if ($code !== 0 || ! is_array($diff) || $diff['state'] !== SchemaDiff::STATE_APPLIED_CLEAN || ! (bool) $diff['matches']) {
                            return false;
                        }
                        $metrics[$name.'Migrations'] = is_array($diff['journalApplied']) ? count($diff['journalApplied']) : 0;
                    }

                    return true;
                });
                $check('installation', function () use (&$metrics): bool {
                    $db = $this->database->connection('pgsql');
                    $marker = $this->markers->on($db);

                    return $this->contexts->runUnscopedConsole(
                        new AccountRef($marker->accountId, 'boxed', 'active', [], []),
                        function () use ($db, $marker, &$metrics): bool {
                            $tenant = $this->tenants->current();
                            $route = $this->authority->resolve($tenant->account);
                            $this->verifier->verify($route, $tenant, $db);
                            $metrics['openTickets'] = (new RecoverRoute)->countUnresolvedTickets(
                                $this->database->connection('control'), $route->deploymentId, $tenant->account->id);

                            return $marker->stage === 'ready' && $route->mode === 'open';
                        },
                    );
                });
                $check('tickets', static fn (): bool => ($metrics['openTickets'] ?? null) === 0);
                $check('backup', function () use ($private, $topology, &$metrics): bool {
                    // The backup owner publishes the last pg_verifybackup-verified manifest atomically.
                    $raw = InstallIntent::file($private.'/backup_manifest');
                    $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                    if (! is_array($manifest)) {
                        return false;
                    }
                    $range = $manifest['WAL-Ranges'][0];
                    $wal = $this->database->connection('pgsql')->selectOne('select timeline_id,
                        pg_wal_lsn_diff(pg_current_wal_lsn(), ?::pg_lsn)::bigint as lag,
                        ?::pg_lsn < ?::pg_lsn as ordered from pg_control_checkpoint()',
                        [$range['End-LSN'], $range['Start-LSN'], $range['End-LSN']]);
                    $metrics['backupWalBytes'] = is_object($wal) && is_numeric($wal->lag ?? null) ? (int) $wal->lag : -1;
                    $mtime = filemtime($private.'/backup_manifest');
                    $metrics['backupAgeSeconds'] = $mtime !== false ? time() - $mtime : -1;
                    $lastNewline = strrpos(rtrim($raw), "\n");

                    return $manifest['PostgreSQL-Backup-Manifest-Version'] === 2
                        && (string) $manifest['System-Identifier'] === $topology['app']['systemIdentifier']
                        && count($manifest['WAL-Ranges']) === 1 && is_object($wal) && $range['Timeline'] === ($wal->timeline_id ?? null)
                        && (bool) ($wal->ordered ?? false) && $metrics['backupWalBytes'] >= 0 && $metrics['backupAgeSeconds'] >= 0
                        && in_array('global/pg_control', array_column($manifest['Files'], 'Path'), true)
                        && $lastNewline !== false
                        && hash_equals($manifest['Manifest-Checksum'], hash('sha256', substr($raw, 0, $lastNewline + 1)));
                });
                foreach ($this->contributors as $contributor) {
                    $check($contributor->probeName(), static function () use ($contributor, &$metrics): bool {
                        return $contributor->check($metrics);
                    });
                }
            }
        } finally {
            foreach ($connected as $alias) {
                $this->database->connection($alias)->rollBack();
            }
        }
        clearstatcache(true);
        $check('transition', fn (): bool => realpath($root.'/current') === $tree && $blocked === $this->barrier->isWriteBlocked($file));

        return ['state' => $errors !== [] ? 'failed' : ($blocked ? 'paused' : 'ready'), 'errors' => $errors] + $metrics;
    }
}
