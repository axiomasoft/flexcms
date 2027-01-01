<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Flex\Schema\Analysis\MigrationStaticAnalyzer;
use Flex\Schema\Data\MigrationIndex;
use Flex\Schema\Data\MigrationTable;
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

        self::assertTrue($report->withinTransaction);
        self::assertSame('Migration', $report->extendsClass);
        self::assertEquals([new MigrationTable('cst_items', physical: true)], $report->createdTables);
        self::assertEquals([new MigrationTable('cst_items', physical: true)], $report->alteredTables);
        self::assertSame([], $report->issues);
    }

    public function test_only_literal_schema_calls_bypass_the_vendor_table_resolver(): void
    {
        $report = $this->analyzer()->analyzeSource(<<<'PHP'
        <?php
        return new class extends PackmanMigration {
            public function up(): void {
                $this->create('logical', fn ($table) => $table->id());
                Schema::create('physical', fn ($table) => $table->id());
                Schema::create($this->table('resolved'), fn ($table) => $table->id());
            }
        };
        PHP);

        self::assertEquals([
            new MigrationTable('logical'),
            new MigrationTable('physical', physical: true),
            new MigrationTable('resolved'),
        ], $report->createdTables);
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
        $codes = $report->issueCodes();

        self::assertFalse($report->withinTransaction);
        self::assertContains('non_transactional_migration', $codes);
        self::assertContains('concurrent_index_forbidden', $codes);
        self::assertContains('unsupported_index_type', $codes);
        self::assertContains('incompatible_drop', $codes);
        self::assertContains('incompatible_type_change', $codes);
        self::assertContains('incompatible_not_null', $codes);
        self::assertContains('incompatible_rename', $codes);
        self::assertContains('explicit_transaction_control', $codes);
        self::assertSame(['cst_old'], $report->droppedTables);
        self::assertEquals([
            new MigrationIndex('idx_x', 'cst_items'),
            new MigrationIndex('idx_hash', 'cst_items'),
        ], $report->createdIndexes);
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
        $codes = $report->issueCodes();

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

        self::assertSame(['cst_alpha', 'cst_beta'], array_column($report->createdTables, 'name'));
        self::assertContains('recursive_helper:loop', $report->unrecognizedEffects);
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
        $codes = $report->issueCodes();

        self::assertContains('incompatible_rename', $codes);
        self::assertContains('incompatible_drop', $codes);
        self::assertContains('heavy_table_lock_forbidden', $codes);
    }

    public function test_detects_sql_smuggling_drops_and_opaque_procedural_sql(): void
    {
        $payloads = [
            "COMMENT ON TABLE t IS \$\$it's\$\$; DROP TABLE users; -- '",
            "COMMENT ON TABLE t IS E'\\''; DROP TABLE users; -- '",
            "/* /* */ ' */ DROP TABLE users; -- '",
        ];
        foreach ($payloads as $sql) {
            $exported = var_export($sql, true);
            $src = "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Support\\Facades\\DB;\nreturn new class extends Migration { public function up(): void { DB::statement({$exported}); } };\n";
            $codes = $this->analyzer()->analyzeSource($src)->issueCodes();
            self::assertContains('incompatible_drop', $codes, "Expected incompatible_drop for: {$sql}");
        }

        foreach ([
            "DO \$\$ BEGIN EXECUTE 'DROP TABLE x'; END \$\$",
            'EXECUTE stmt_name',
            'CREATE PROCEDURE p() LANGUAGE sql AS $$ SELECT 1 $$',
            'CREATE RULE r AS ON INSERT TO t DO NOTHING',
            'CREATE OR REPLACE FUNCTION f() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NEW; END; $$',
            'CREATE FUNCTION f() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$',
            "CREATE FUNCTION f() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN EXECUTE 'DROP TABLE x'; RETURN NEW; END; \$\$",
            "SELECT 'unterminated",
            '/* /* unclosed */',
            'SELECT $$unclosed',
        ] as $sql) {
            $exported = var_export($sql, true);
            $src = "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Support\\Facades\\DB;\nreturn new class extends Migration { public function up(): void { DB::statement({$exported}); } };\n";
            $codes = $this->analyzer()->analyzeSource($src)->issueCodes();
            self::assertContains('opaque_sql', $codes, "Expected opaque_sql for: {$sql}");
        }
    }

    public function test_allows_readonly_create_trigger_function(): void
    {
        $src = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Support\Facades\DB;

        return new class extends Migration {
            public function up(): void {
                DB::statement(<<<'SQL'
        CREATE FUNCTION pub_check_redirect() RETURNS trigger LANGUAGE plpgsql AS $fn$
        BEGIN
            IF NOT EXISTS (SELECT 1 FROM pub_routes r WHERE r.kind = 'canonical') THEN
                RAISE EXCEPTION 'missing_canonical' USING ERRCODE = '23514';
            END IF;
            RETURN NEW;
        END;
        $fn$;
        SQL);
            }
        };
        PHP;

        self::assertSame([], $this->analyzer()->analyzeSource($src)->issues);
    }

    public function test_only_an_index_dropped_first_counts_as_rebuilt(): void
    {
        $src = <<<'PHP'
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Support\Facades\DB;

        return new class extends Migration {
            public function up(): void {
                DB::statement('CREATE UNIQUE INDEX cst_early_uq ON cst_items (name)');
                DB::statement('DROP INDEX IF EXISTS cst_items_uq');
                DB::statement('DROP INDEX IF EXISTS cst_early_uq');
                DB::statement('CREATE UNIQUE INDEX cst_items_uq ON cst_items (name)');
                DB::statement('CREATE INDEX cst_new_idx ON cst_items (name)');
            }
        };
        PHP;

        self::assertEquals([
            new MigrationIndex('cst_early_uq', 'cst_items'),
            new MigrationIndex('cst_items_uq', 'cst_items', replaces: true),
            new MigrationIndex('cst_new_idx', 'cst_items'),
        ], $this->analyzer()->analyzeSource($src)->createdIndexes);
    }

    private function analyzer(): MigrationStaticAnalyzer
    {
        return $this->analyzer ?? throw new \LogicException('Fixture not initialized.');
    }
}
