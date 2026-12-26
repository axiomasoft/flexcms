<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Delivery\Bootstrap\PrivateState;
use FlexCMS\Delivery\Installation\InstallFailure as Guard;
use FlexCMS\Delivery\Schema\SchemaDiff;
use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class PlanInstall
{
    public const array CONNECTIONS = ['control' => 'control', 'pgsql' => 'app'];

    public const string LOCK = 'flexcms.install.v1';

    public function handle(InstallIntent $intent): InstallPlan
    {
        foreach (self::CONNECTIONS as $alias => $name) {
            $this->identity($intent, DB::connection($alias), $name);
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
                Guard::check(! DB::connection($alias)->scalar("select exists(select from pg_class c join pg_namespace n on n.oid=c.relnamespace where n.nspname='public')"), 'unowned_schema');
            }
        }
        if ($schemas['pgsql']['state'] !== SchemaDiff::STATE_BEFORE_CLEAN) {
            Guard::check($schemas['control']['state'] === SchemaDiff::STATE_APPLIED_CLEAN, 'schema_order');
        }
        if ($schemas['pgsql']['state'] === SchemaDiff::STATE_APPLIED_CLEAN) {
            app(RunStep::class)->history($plan);
        }
        if ($schemas['control']['state'] === SchemaDiff::STATE_APPLIED_CLEAN) {
            $routes = DB::connection('control')->table('corex_scope_routes');
            if ($routes->exists()) {
                Guard::check($schemas['pgsql']['state'] === SchemaDiff::STATE_APPLIED_CLEAN && DB::table('dlv_installations')->exists(), 'foreign_route');
                app(ProvisionRoute::class)->verify($plan);
            }
        }

        return $plan;
    }

    private function identity(InstallIntent $intent, Connection $db, string $name): void
    {
        $row = $db->selectOne("select system_identifier::text || '/' || current_database() || '#' || oid::text as identity,
            current_schema() as schema from pg_control_system(), pg_database where datname=current_database()", [], false);
        Guard::check($row->identity === $intent->state->{$name.'DbIdentity'} && $row->schema === 'public', 'connection_identity');
    }

    private function runtime(InstallIntent $intent, string $alias, string $name, bool $switch): void
    {
        $target = $switch ? $alias : 'runtime_'.$name;
        $config = $intent->runtime[$name] + config("database.connections.$alias");
        DB::purge($target);
        config(["database.connections.$target" => $config]);
        $db = DB::connection($target);
        $this->identity($intent, $db, $name);
        $row = $db->selectOne("select current_user as login, rolsuper or rolcreatedb or rolcreaterole or rolreplication or rolbypassrls
            or has_schema_privilege('public','create') or has_database_privilege(current_database(),'create')
            or exists(select from pg_auth_members where member=pg_roles.oid and roleid not in ('pg_read_all_data'::regrole, 'pg_write_all_data'::regrole))
            or exists(select from pg_tables where schemaname='public' and tableowner=current_user) as ddl
            from pg_roles where rolname=current_user");
        Guard::check($row && $row->login === $config['username'] && ! $row->ddl, 'runtime_ddl');
        if (! $switch) {
            $db->beginTransaction();
            Guard::check($db->scalar('select pg_try_advisory_xact_lock(hashtext(?))', [self::LOCK]), 'install_busy');
        }
    }

    public function release(): void
    {
        foreach (self::CONNECTIONS as $name) {
            $alias = 'runtime_'.$name;
            if ($db = DB::getConnections()[$alias] ?? null) {
                $db->rollBack();
                DB::purge($alias);
            }
        }
    }

    private function schema(InstallIntent $intent, string $alias, string $mode): array
    {
        $name = self::CONNECTIONS[$alias];
        $this->identity($intent, DB::connection($alias), $name);
        $code = Artisan::call('flexcms:schema', ['--mode' => $mode, '--connection' => $alias,
            '--database' => $intent->config[$name.'Db']['database'], '--profile' => $intent->receipt->profile,
            '--release' => $intent->state->desiredRelease, '--json' => true]);
        $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        Guard::check($code === 0 || ($mode === 'compare' && isset($output['state'])), 'schema_'.$mode);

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
            Guard::check($this->schema($intent, $alias, 'compare')['matches'], 'schema_drift');
            $this->runtime($intent, $alias, $name, true);
            $plan->boundary("after.$name");
        }
    }
}
