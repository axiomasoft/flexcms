<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Schema\Data\SchemaDiff;
use Flex\Setup\Contracts\InstallationStore;
use Flex\Setup\InstallFailure as Guard;
use Flex\Trust\Clients\PrivateState;
use Flex\Trust\Verify\CanonicalJson as Json;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final readonly class PlanInstall
{
    public const array CONNECTIONS = ['control' => 'control', 'pgsql' => 'app'];

    public const string LOCK = 'flexcms.install.v1';

    public function __construct(
        private DatabaseManager $database,
        private Repository $config,
        private Kernel $console,
        private RunStep $steps,
        private InstallationStore $installations,
        private ProvisionRoute $route,
    ) {}

    public function handle(InstallIntent $intent): InstallPlan
    {
        foreach (self::CONNECTIONS as $alias => $name) {
            $this->identity($intent, $this->database->connection($alias), $name);
            $this->runtime($intent, $alias, $name, false);
        }
        $schemas = [];
        foreach (self::CONNECTIONS as $alias => $name) {
            $plan = $this->schema($intent, $alias, 'plan');
            $diff = $this->schema($intent, $alias, 'compare');
            Guard::check(in_array($diff['state'], [SchemaDiff::STATE_BEFORE_CLEAN, SchemaDiff::STATE_APPLIED_CLEAN,
                SchemaDiff::STATE_PARTIAL_PREFIX], true), 'schema_drift');
            $schemas[$alias] = ['planDigest' => $plan['planDigest'], 'state' => $diff['state']];
        }
        $plan = new InstallPlan($intent, $schemas);
        $path = $intent->location->privateDir.'/schema-intent.json';

        if (file_exists($path) || is_link($path)) {
            Guard::check(trim(InstallIntent::file($path)) === $this->journal($plan), 'schema_intent');
        } else {
            foreach ($schemas as $schema) {
                Guard::check($schema['state'] === SchemaDiff::STATE_BEFORE_CLEAN, 'unowned_schema');
            }
            foreach (array_keys(self::CONNECTIONS) as $alias) {
                Guard::check(! (bool) $this->database->connection($alias)->scalar("select exists(select from pg_class c join pg_namespace n on n.oid=c.relnamespace where n.nspname='public')"), 'unowned_schema');
            }
        }
        if ($schemas['pgsql']['state'] !== SchemaDiff::STATE_BEFORE_CLEAN) {
            Guard::check($schemas['control']['state'] === SchemaDiff::STATE_APPLIED_CLEAN, 'schema_order');
        }
        if ($schemas['pgsql']['state'] === SchemaDiff::STATE_APPLIED_CLEAN) {
            $this->steps->history($plan);
        }
        if ($schemas['control']['state'] === SchemaDiff::STATE_APPLIED_CLEAN) {
            $routes = $this->database->connection('control')->table('scp_routes');
            if ($routes->exists()) {
                Guard::check($schemas['pgsql']['state'] === SchemaDiff::STATE_APPLIED_CLEAN && $this->installations->exists(), 'foreign_route');
                $this->route->verify($plan);
            }
        }

        return $plan;
    }

    private function identity(InstallIntent $intent, Connection $db, string $name): void
    {
        $row = $db->selectOne("select system_identifier::text || '/' || current_database() || '#' || oid::text as identity,
            current_schema() as schema from pg_control_system(), pg_database where datname=current_database()", [], false);
        $expectedIdentity = $name === 'app' ? $intent->state->appDbIdentity : $intent->state->controlDbIdentity;
        Guard::check(is_object($row) && ($row->identity ?? null) === $expectedIdentity && ($row->schema ?? null) === 'public', 'connection_identity');
    }

    private function runtime(InstallIntent $intent, string $alias, string $name, bool $switch): void
    {
        $target = $switch ? $alias : 'runtime_'.$name;
        $baseConn = $this->config->get("database.connections.$alias");
        Guard::check(is_array($baseConn), 'connection_config');
        $config = $intent->runtime[$name] + $baseConn;
        $this->database->purge($target);
        $this->config->set("database.connections.$target", $config);
        $db = $this->database->connection($target);
        $this->identity($intent, $db, $name);
        $row = $db->selectOne("select current_user as login, rolsuper or rolcreatedb or rolcreaterole or rolreplication or rolbypassrls
            or has_schema_privilege('public','create') or has_database_privilege(current_database(),'create')
            or exists(select from pg_auth_members where member=pg_roles.oid and roleid not in ('pg_read_all_data'::regrole, 'pg_write_all_data'::regrole))
            or exists(select from pg_tables where schemaname='public' and tableowner=current_user) as ddl
            from pg_roles where rolname=current_user");
        Guard::check(is_object($row) && ($row->login ?? null) === ($config['username'] ?? null) && ! (bool) ($row->ddl ?? true), 'runtime_ddl');
        if (! $switch) {
            $db->beginTransaction();
            Guard::check((bool) $db->scalar('select pg_try_advisory_xact_lock(hashtext(?))', [self::LOCK]), 'install_busy');
        }
    }

    public function release(): void
    {
        foreach (self::CONNECTIONS as $name) {
            $alias = 'runtime_'.$name;
            $db = $this->database->getConnections()[$alias] ?? null;
            if ($db !== null) {
                $db->rollBack();
                $this->database->purge($alias);
            }
        }
    }

    /** @return array<string, mixed> */
    private function schema(InstallIntent $intent, string $alias, string $mode): array
    {
        $name = self::CONNECTIONS[$alias];
        $this->identity($intent, $this->database->connection($alias), $name);
        /** @var array<string, mixed> $dbCfg */
        $dbCfg = $intent->config[$name.'Db'];
        $code = $this->console->call('flexcms:schema', ['--mode' => $mode, '--connection' => $alias,
            '--database' => $dbCfg['database'], '--profile' => $intent->receipt->profile,
            '--release' => $intent->state->desiredRelease, '--json' => true]);
        $output = json_decode($this->console->output(), true, flags: JSON_THROW_ON_ERROR);
        Guard::check(is_array($output) && ($code === 0 || ($mode === 'compare' && isset($output['state']))), 'schema_'.$mode);
        /** @var array<string, mixed> $output */

        return $output;
    }

    private function journal(InstallPlan $plan): string
    {
        return Json::encode(['format' => 'schema-intent.v1', 'operationId' => $plan->operation, 'input' => $plan->digest]);
    }

    public function apply(InstallPlan $plan): void
    {
        $intent = $plan->intent;
        $path = $intent->location->privateDir.'/schema-intent.json';
        if (! file_exists($path)) {
            (new PrivateState)->atomicWriteAndVerify($path, $this->journal($plan), 0600);
        }
        foreach (self::CONNECTIONS as $alias => $name) {
            $plan->boundary("before.$name");
            if ($plan->schemas[$alias]['state'] !== SchemaDiff::STATE_APPLIED_CLEAN) {
                $this->schema($intent, $alias, 'apply');
                $plan->boundary("effect.$name");
            }
            Guard::check((bool) $this->schema($intent, $alias, 'compare')['matches'], 'schema_drift');
            $this->runtime($intent, $alias, $name, true);
            $plan->boundary("after.$name");
        }
    }
}
