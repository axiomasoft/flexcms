<?php

declare(strict_types=1);

use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Sites\{SiteScope, Viewer};
use FlexCMS\Sites\Installation\VerifiedInstall;
use Illuminate\Console\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Events\{MigrationEnded, QueryExecuted};

require_once getcwd().'/vendor/autoload.php';

Application::starting(static function () {
    $events = app('events');
    $fault = getenv('INSTALL_INTERRUPT');
    if ($fault === 'copy') {
        config(['database.connections.pgsql.database'=>'t06_cycle_app']);
    }
    $record = static function ($row) {
        file_put_contents(getenv('INSTALL_TRACE'), json_encode($row, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
    };
    $events->listen('installation.http', static fn (...$args) => $record(['http'=>$args]));
    $events->listen(MigrationEnded::class, static function ($event) use ($fault, $record) {
        $record(['migration'=>$event->method]);
        if ($fault === 'during.ddl') {
            throw new InstallFailure('interrupt');
        }
    });
    $events->listen(QueryExecuted::class, static function ($event) use ($record) {
        if ($event->connectionName === 'pgsql' && in_array(strtolower(strtok($event->sql, ' ')), ['insert','update','delete'], true)) {
            $pdo = $event->connection->getPdo();
            $record(['write'=>trim(explode(' ', $event->sql)[str_starts_with($event->sql, "insert") ? 2 : 1], '"'), 'session'=>$pdo->query('select pg_backend_pid() pid,pg_current_xact_id()::text xid')->fetch(PDO::FETCH_ASSOC),
                'level'=>$event->connection->transactionLevel()]);
        }
    });
    $events->listen('installation.boundary', static function ($point) use ($fault, $record) {
        $record(['point'=>$point]);
        if (str_starts_with($point,'saved.')) {
            $db = DB::connection();
            $sql = 'select pg_backend_pid() as pid, pg_current_xact_id()::text as xid,
                (select count(*) from dlv_steps) as steps, (select count(*) from sit_users) as users,
                (select count(*) from sit_sites) as sites, (select count(*) from aut_role_assignments) as roles,
                (select count(*) from dlv_installations) as markers, (select count(*) from dlv_receipts) as receipts';
            $dirty = $db->selectOne($sql);
            $second = DB::build(['name'=>'second'] + $db->getConfig());
            $third = DB::build(['name'=>'third'] + $db->getConfig());
            $second->beginTransaction();
            $competing = $second->selectOne($sql);
            $third->beginTransaction();
            $outside = $third->selectOne($sql);
            $active = $third->select('select pid from pg_stat_activity where xact_start is not null and pid in (?,?,?)',
                [$dirty->pid, $competing->pid, $outside->pid]);
            $record(['point'=>$point, 'inside'=>$dirty, 'second'=>$competing, 'outside'=>$outside, 'active'=>array_column($active, 'pid'),
                'outstanding'=>DB::connection('control')->table('corex_scope_tickets')->where('state','outstanding')->count()]);
            if ($fault === 'split' && $point === 'saved.admin') {
                $proc = proc_open([PHP_BINARY,__DIR__.'/Contender.php'], [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
                fwrite($pipes[0], json_encode([$db->getConfig(), $db->table('dlv_steps')->where('step','admin.v1')->first()]));
                fclose($pipes[0]);
                $writer = (int)fgets($pipes[1]);
                for ($retry=0; $retry<60; ++$retry) {
                    $block = $third->scalar('select ? = any(pg_blocking_pids(?))', [$dirty->pid, $writer]);
                    if ($block) {
                        break;
                    }
                    usleep(10000);
                }
                $outcome = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $record(['blocked'=>$block,'writer'=>$writer,'owner'=>$dirty->pid,'outcome'=>$outcome,'exit'=>proc_close($proc)]);
            }
            $third->rollBack();
            if ($fault === 'split' && $point === 'saved.admin') {
                DB::setDefaultConnection($second->getName());
            } else {
                $second->rollBack();
            }
        }
        if ($fault === $point) {
            throw new InstallFailure('interrupt');
        }
    });
    register_shutdown_function(static function () use ($record) {
        $record(['context'=>[app()->bound(SiteScope::class),app()->bound(Viewer::class),
            app()->bound('sites.data'),app()->bound(VerifiedInstall::class),DB::getDefaultConnection(),DB::transactionLevel()]]);
    });
});
