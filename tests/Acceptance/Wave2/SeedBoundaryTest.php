<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use FlexStore\Storefront\Tests\SeedInstallation;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/packages/storefront/tests/SeedInstallation.php';

final class SeedBoundaryTest extends TestCase
{
    public function test_signed_install_checks_both_locks_before_recording_the_receipt(): void
    {
        SeedInstallation::run(function ($state, array $env) {
            $store = getenv('PROFILE') === 'store';
            $observer = $this->connection('DB_', $state->appDbIdentity);
            $control = $this->connection('DB_CONTROL_', $state->controlDbIdentity);
            $probe = dirname(__DIR__, 3).'/packages/storefront/tests/seed-probe.php';
            $run = function (string $mode, string $expectedStop) use ($probe, $state, $env, $control): array {
                $child = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', $probe, $mode],
                    $state->verifiedTreePath, $env + ['SITES_DEPLOYMENT' => false, 'SITES_INSTALLER_ID' => false]);
                $child->run();
                self::assertTrue($child->isSuccessful(), $child->getErrorOutput().$child->getOutput());
                $trace = json_decode($child->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                if ($dir = getenv('T22_EVIDENCE_DIR')) {
                    file_put_contents("$dir/seed-trace.log", json_encode(['mode' => $mode] + $trace, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
                }
                self::assertSame($expectedStop, $trace['stop'], json_encode($trace));
                self::assertSame($state->operationId, $trace['operation'], json_encode($trace));
                self::assertSame(0, $control->table('public.corex_scope_tickets')
                    ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])->count());

                return $trace;
            };
            $steps = $observer->table('dlv_steps')->where('step', 'storefront.v1');
            if ($store) {
                foreach (['lose' => 'install_lock_lost', 'interrupt' => 'after_receipt'] as $mode => $error) {
                    $failed = $run($mode, $error);
                    self::assertSame(['cmz_stock_movements'], array_keys($failed['writes']));
                    self::assertNotSame($observer->scalar('select pg_backend_pid()'), $failed['writes']['cmz_stock_movements']['pid']);
                    self::assertSame(0, $observer->table('cmz_stock_movements')->count());
                    self::assertSame(0, $observer->table('cmz_stores')->count());
                    self::assertSame(0, $steps->count());
                    if ($mode === 'lose') {
                        self::assertSame(['before.seed'], $failed['events']);
                    } else {
                        self::assertSame(['before.seed', 'effect.storefront'], $failed['events']);
                        $this->assertIsolation($failed);
                    }
                }
            }
            $success = $run('install', 'seed_complete');
            if (! $store) {
                self::assertSame(['before.seed', 'after.seed'], $success['events']);
                self::assertSame([], $success['writes']);
                self::assertSame(0, $steps->count());
                self::assertNull($observer->scalar("select to_regclass('public.cmz_stock_movements')"));

                return;
            }

            self::assertSame(['before.seed', 'effect.storefront', 'after.seed'], $success['events']);
            $this->assertIsolation($success);
            self::assertSame($success['boundary'], $success['writes']['dlv_steps']);
            $row = $steps->sole();
            self::assertSame(['done', $state->operationId, $success['input']], [$row->stage, $row->operation_id, $row->input_hash]);
            $retry = $run('retry', 'seed_complete');
            self::assertSame(['before.seed', 'after.seed'], $retry['events']);
            self::assertSame([], $retry['writes']);
            self::assertSame($success['input'], $retry['input']);
            self::assertEquals($row, $steps->sole());
            self::assertSame([1], $observer->table('cmz_stock_movements')->where('kind', 'receipt')->pluck('delta')->all());
        });
    }

    private function assertIsolation(array $trace): void
    {
        self::assertSame([1, 0], $trace['inside']);
        self::assertSame([0, 0], $trace['outside']);
        self::assertNotSame($trace['observer'], $trace['boundary']['pid']);
        self::assertSame($trace['writes']['cmz_stock_movements'], $trace['boundary']);
    }

    private function connection(string $prefix, string $expectedIdentity): PostgresConnection
    {
        $host = getenv($prefix.'HOST');
        $db = getenv($prefix.'DATABASE');
        $connection = new PostgresConnection(new \PDO("pgsql:host=$host;dbname=$db", 'postgres', 'postgres'));
        self::assertSame(17, (int) $connection->scalar("select current_setting('server_version_num')::int / 10000"));
        self::assertSame($expectedIdentity, $connection->scalar(
            "select system_identifier::text || '/' || current_database() || '#' || oid::text
             from pg_control_system(), pg_database where datname = current_database()"
        ));

        return $connection;
    }
}
