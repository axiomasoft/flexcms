<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use Flex\Kernel\Database\DirectStateMutationException;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Unit\Core\Kernel\Support\FakePgConnection;

final class StateMachineAndSqlGuardTest extends TestCase
{
    public function test_sql_guard_allows_state_update_only_inside_run_guarded(): void
    {
        $guard = new StateMachineSqlGuard;
        $db = new FakePgConnection;

        // Direct UPDATE outside runGuarded() MUST be rejected
        $db->beginTransaction();
        try {
            try {
                $guard->assertQueryAllowed("UPDATE crm.deals SET status = 'won' WHERE id = '1'", $db);
                self::fail('Expected DirectStateMutationException for raw UPDATE status.');
            } catch (DirectStateMutationException) {
                self::addToAssertionCount(1);
            }

            // Unrelated non-state UPDATE is permitted
            $guard->assertQueryAllowed("UPDATE crm.deals SET title = 'Updated Title' WHERE id = '1'", $db);

            // Authorized transition via runGuarded() activates SQL guard + TX-local GUC token
            $capturedToken = $guard->runGuarded(
                'won',
                ['crm.deals'],
                function (string $token) use ($guard, $db): string {
                    $guard->assertQueryAllowed("UPDATE crm.deals SET status = 'won' WHERE id = '1'", $db);
                    self::assertTrue($guard->isActive($db));
                    self::assertSame($token, $db->transactionGucs[StateMachineSqlGuard::DEFAULT_GUC_NAME] ?? null);

                    return $token;
                },
                $db,
            );

            self::assertNotEmpty($capturedToken);
            self::assertFalse($guard->isActive($db));
            self::assertSame('', $db->transactionGucs[StateMachineSqlGuard::DEFAULT_GUC_NAME] ?? null);

            // Subsequent direct status mutation in the SAME TX after runGuarded() exits is rejected again!
            try {
                $guard->assertQueryAllowed("UPDATE crm.deals SET status = 'open' WHERE id = '1'", $db);
                self::fail('Expected DirectStateMutationException after runGuarded() left.');
            } catch (DirectStateMutationException) {
                self::addToAssertionCount(1);
            }
        } finally {
            $db->rollBack();
        }
    }

    public function test_upsert_on_conflict_direct_status_mutation_is_blocked_outside_fire(): void
    {
        $guard = new StateMachineSqlGuard;

        $this->expectException(DirectStateMutationException::class);
        $guard->assertQueryAllowed(
            'INSERT INTO "tasks"."items" (id, status) VALUES (?, ?) ON CONFLICT (id) DO UPDATE SET "status" = EXCLUDED.status',
            protectedTables: ['tasks.items' => ['status']],
        );
    }

    public function test_failed_entry_leaves_no_active_guard_frame(): void
    {
        $db = self::createMock(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $db->expects(self::once())->method('selectOne')->willThrowException(new RuntimeException('set_config failed'));
        $guard = new StateMachineSqlGuard;

        $caughtGuard = null;
        try {
            $guard->runGuarded('item', ['tasks.items'], fn (): never => self::fail('Callback ran after a failed guard entry.'), $db);
        } catch (RuntimeException $e) {
            $caughtGuard = $e;
            self::assertSame('set_config failed', $e->getMessage());
            self::assertFalse($guard->isActive($db));
        }
        self::assertInstanceOf(RuntimeException::class, $caughtGuard, 'Expected guard entry failure.');
    }

    public function test_nested_guards_restore_the_value_of_each_changed_setting(): void
    {
        $db = new FakePgConnection;
        $guard = new StateMachineSqlGuard;
        $db->beginTransaction();
        $db->transactionGucs['app.outer_guard'] = 'original';

        try {
            $guard->runGuarded('outer', ['crm.deals'], function (string $outerToken) use ($db, $guard): void {
                $guard->runGuarded('inner', ['tasks.items'], function (string $innerToken) use ($db, $outerToken): void {
                    self::assertSame($outerToken, $db->transactionGucs['app.outer_guard']);
                    self::assertSame($innerToken, $db->transactionGucs['app.inner_guard']);
                }, $db, 'app.inner_guard');
                self::assertSame('', $db->transactionGucs['app.inner_guard']);
                $guard->runGuarded('same setting', ['crm.deals'], static fn (): null => null, $db, 'app.outer_guard');
                self::assertSame($outerToken, $db->transactionGucs['app.outer_guard']);
                self::assertSame($outerToken, $guard->currentToken($db));
            }, $db, 'app.outer_guard');
            self::assertSame('original', $db->transactionGucs['app.outer_guard']);
            self::assertFalse($guard->isActive($db));
        } finally {
            $db->rollBack();
        }
    }

    public function test_connection_guard_blocks_a_real_quoted_update_outside_fire(): void
    {
        $db = new SQLiteConnection(new PDO('sqlite::memory:'));
        (new StateMachineSqlGuard)->protectConnection($db, ['main.deals' => ['status']]);
        $db->statement('CREATE TABLE deals (id INTEGER, status TEXT, title TEXT)');
        $db->table('deals')->insert(['id' => 1, 'status' => 'open', 'title' => 'before']);
        $db->table('main.deals')->where('id', 1)->update(['title' => 'after']);

        try {
            $db->table('main.deals')->where('id', 1)->update(['status' => 'won']);
            self::fail('Expected the connection to reject a direct status update.');
        } catch (DirectStateMutationException) {
            $row = $db->selectOne('SELECT status, title FROM deals WHERE id = 1');
            self::assertSame('open', $row->status);
            self::assertSame('after', $row->title);
        }
    }

    public function test_blocks_pg_row_assignment_merge_and_subquery_set_bypasses(): void
    {
        $guard = new StateMachineSqlGuard;
        $queries = [
            "UPDATE crm.deals SET (status, title) = ('won', 'x') WHERE id = '1'",
            "UPDATE crm.deals SET updated_at = EXTRACT(EPOCH FROM now()), status = 'won' WHERE id = '1'",
            "MERGE INTO crm.deals d USING src s ON d.id = s.id WHEN MATCHED THEN UPDATE SET status = 'won'",
            "UPDATE crm.deals SET note = \$\$WHERE\$\$, status /* c */ = 'won' WHERE id = '1'",
            'UPDATE U&"d\\0065als" SET status = \'won\'',
        ];
        foreach ($queries as $sql) {
            try {
                $guard->assertQueryAllowed($sql);
                self::fail('Expected DirectStateMutationException for: '.$sql);
            } catch (DirectStateMutationException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
