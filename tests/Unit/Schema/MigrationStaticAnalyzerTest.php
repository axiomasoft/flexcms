<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use FlexCMS\Schema\Analysis\MigrationStaticAnalyzer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MigrationStaticAnalyzer::class)]
final class MigrationStaticAnalyzerTest extends TestCase
{
    private ?MigrationStaticAnalyzer $analyzer = null;

    protected function setUp(): void
    {
        $this->analyzer = new MigrationStaticAnalyzer;
    }

    public function test_accepts_clean_transactional_create_table_migration(): void
    {
        $src = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void {
                Schema::create('cst_items', function (Blueprint $table): void {
                    $table->id();
                    $table->string('name');
                });
                Schema::table('cst_items', function (Blueprint $table): void {
                    $table->string('note')->nullable();
                    $table->string('status')->default('new');
                });
            }
        };
        PHP;

        $report = $this->analyzer()->analyzeSource($src);

        self::assertTrue($report['withinTransaction']);
        self::assertSame('Migration', $report['extendsClass']);
        self::assertSame(['cst_items'], $report['createdTables']);
        self::assertSame(['cst_items'], $report['alteredTables']);
        self::assertSame([], $report['issues']);
    }

    public function test_detects_forbidden_sql_operations(): void
    {
        $src = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Support\Facades\DB;

        return new class extends Migration {
            public $withinTransaction = false;

            public function up(): void {
                DB::statement('CREATE INDEX CONCURRENTLY idx_x ON cst_items (name)');
                DB::statement('CREATE INDEX idx_hash ON cst_items USING hash (name)');
                DB::statement('DROP TABLE IF EXISTS cst_old');
                DB::statement('ALTER TABLE cst_items ALTER COLUMN name TYPE text, ALTER COLUMN code SET NOT NULL, DROP COLUMN legacy, RENAME COLUMN a TO b');
                DB::statement('BEGIN');
            }
        };
        PHP;

        $report = $this->analyzer()->analyzeSource($src);
        $codes = array_column($report['issues'], 'code');

        self::assertFalse($report['withinTransaction']);
        self::assertContains('non_transactional_migration', $codes);
        self::assertContains('concurrent_index_forbidden', $codes);
        self::assertContains('unsupported_index_type', $codes);
        self::assertContains('incompatible_drop', $codes);
        self::assertContains('incompatible_type_change', $codes);
        self::assertContains('incompatible_not_null', $codes);
        self::assertContains('incompatible_rename', $codes);
        self::assertContains('explicit_transaction_control', $codes);
        self::assertSame(['cst_old'], $report['droppedTables']);
        self::assertSame([
            ['name' => 'idx_x', 'table' => 'cst_items'],
            ['name' => 'idx_hash', 'table' => 'cst_items'],
        ], $report['createdIndexes']);
    }

    public function test_detects_blueprint_incompatible_alter_operations_and_hardcoded_connection(): void
    {
        $src = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void {
                Schema::connection('tenant')->table('cst_orders', function (Blueprint $table): void {
                    $table->string('ignored');
                });
                Schema::table('cst_orders', function (Blueprint $table): void {
                    $table->string('required_col');
                    $table->string('old_col')->dropColumn('old_col');
                    $table->string('kind')->nullable(false)->change();
                    $table->index(['kind'], 'idx_kind', 'hash');
                });
            }
        };
        PHP;

        $report = $this->analyzer()->analyzeSource($src);
        $codes = array_column($report['issues'], 'code');

        self::assertContains('connection_mismatch', $codes);
        self::assertContains('incompatible_not_null', $codes);
        self::assertContains('incompatible_drop', $codes);
        self::assertContains('incompatible_type_change', $codes);
        self::assertContains('unsupported_index_type', $codes);
    }

    public function test_follows_helper_methods_and_flags_recursive_helpers(): void
    {
        $src = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void {
                $this->make('cst_alpha');
                $this->make('cst_beta');
                $this->loop();
            }

            private function make(string $table): void {
                Schema::create($table, function (Blueprint $t): void {
                    $t->id();
                });
            }

            private function loop(): void {
                $this->loop();
            }
        };
        PHP;

        $report = $this->analyzer()->analyzeSource($src);

        self::assertSame(['cst_alpha', 'cst_beta'], $report['createdTables']);
        self::assertContains('recursive_helper:loop', $report['unrecognizedEffects']);
    }

    public function test_detects_schema_rename_blueprint_rename_column_and_heavy_locks(): void
    {
        $src = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void {
                Schema::rename('cst_old', 'cst_new');
                Schema::table('cst_items', function (Blueprint $table): void {
                    $table->renameColumn('old_name', 'new_name');
                    $table->dropColumn('legacy');
                });
                DB::statement('TRUNCATE TABLE cst_items');
                DB::statement('VACUUM FULL cst_items');
            }
        };
        PHP;

        $report = $this->analyzer()->analyzeSource($src);
        $codes = array_column($report['issues'], 'code');

        self::assertContains('incompatible_rename', $codes);
        self::assertContains('incompatible_drop', $codes);
        self::assertContains('heavy_table_lock_forbidden', $codes);
    }

    private function analyzer(): MigrationStaticAnalyzer
    {
        return $this->analyzer ?? throw new \LogicException('Fixture not initialized.');
    }
}
