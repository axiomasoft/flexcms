<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Database\Sql\PgTableReferenceScanner;
use PHPUnit\Framework\TestCase;

final class PgTableReferenceScannerTest extends TestCase
{
    private ?PgTableReferenceScanner $scanner = null;

    protected function setUp(): void
    {
        $this->scanner = new PgTableReferenceScanner;
    }

    private function scanner(): PgTableReferenceScanner
    {
        return $this->scanner ??= new PgTableReferenceScanner;
    }

    public function test_extracts_select_join_insert_update_delete_merge_and_ddl_access_modes(): void
    {
        $sql = <<<'SQL'
            SELECT d.id FROM sales.deals d
            LEFT JOIN sales.contacts c ON c.id = d.contact_id;
            INSERT INTO sales.activities (id, deal_id) VALUES (1, 2);
            UPDATE sales.deals SET stage_id = 3 FROM sales.stages s WHERE s.id = 3;
            DELETE FROM sales.drafts USING sales.archive a WHERE sales.drafts.id = a.id;
            MERGE INTO sales.leads target USING sales.import_batch src ON target.id = src.id
            WHEN MATCHED THEN UPDATE SET status = 'merged';
            ALTER TABLE sales.deals ADD COLUMN priority int;
            CREATE TABLE sales.notes (id uuid PRIMARY KEY);
            TRUNCATE TABLE sales.temp_queue;
            GRANT SELECT ON TABLE sales.deals TO app_reader;
            REVOKE DELETE ON TABLE sales.deals FROM app_reader;
            ALTER TABLE sales.timeline ATTACH PARTITION sales.timeline_2026_12 FOR VALUES FROM ('2026-12-01') TO ('2027-01-01');
            ALTER TABLE sales.timeline DETACH PARTITION sales.timeline_2025_01 CONCURRENTLY;
            SQL;

        $result = $this->scanner()->scan($sql);

        self::assertFalse($result['dynamic_sql_unverifiable']);
        self::assertSame([], $result['cte_names']);
        self::assertContains(['schema' => 'sales', 'table' => 'deals', 'access' => 'READ'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'contacts', 'access' => 'READ'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'activities', 'access' => 'WRITE'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'deals', 'access' => 'WRITE'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'stages', 'access' => 'READ'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'drafts', 'access' => 'WRITE'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'archive', 'access' => 'READ'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'leads', 'access' => 'WRITE'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'import_batch', 'access' => 'READ'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'deals', 'access' => 'DDL'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'notes', 'access' => 'DDL'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'temp_queue', 'access' => 'DDL'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'timeline', 'access' => 'DDL'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'timeline_2026_12', 'access' => 'DDL'], $result['tables']);
        self::assertContains(['schema' => 'sales', 'table' => 'timeline_2025_01', 'access' => 'DDL'], $result['tables']);

        // Ensure role name after REVOKE ... FROM app_reader is NOT misclassified as a table
        $tableNames = array_column($result['tables'], 'table');
        self::assertNotContains('app_reader', $tableNames);
    }

    public function test_default_privileges_do_not_hide_explicit_grant_and_revoke_table_targets(): void
    {
        $result = $this->scanner()->scan(<<<'SQL'
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA local
                GRANT SELECT ON TABLES TO cp_runtime;
            ALTER DEFAULT PRIVILEGES IN SCHEMA local
                REVOKE GRANT OPTION FOR SELECT ON TABLES FROM cp_runtime;
            GRANT SELECT ON TABLE "tables" TO cp_runtime;
            REVOKE SELECT ON TABLE foreign_schema.private_data FROM cp_runtime;
            SQL);

        self::assertFalse($result['dynamic_sql_unverifiable']);
        self::assertSame([
            ['schema' => null, 'table' => 'tables', 'access' => 'DDL'],
            ['schema' => 'foreign_schema', 'table' => 'private_data', 'access' => 'DDL'],
        ], $result['tables']);
        self::assertSame([], $this->scanner()->scan(
            'ALTER DEFAULT PRIVILEGES GRANT SELECT ON TABLES TO cp_runtime;',
        )['tables']);
        self::assertTrue($this->scanner()->scan('GRANT SELECT ON TABLE {relation} TO cp_runtime;')['dynamic_sql_unverifiable']);
    }

    public function test_walks_recursive_and_chained_cte_bodies_and_excludes_cte_names(): void
    {
        $sql = <<<'SQL'
            WITH RECURSIVE cte AS (
                SELECT id, parent_id FROM sales.deals WHERE parent_id IS NULL
                UNION ALL
                SELECT d.id, d.parent_id FROM sales.deals d
                JOIN cte ON cte.id = d.parent_id
            ),
            secondary_cte AS MATERIALIZED (
                SELECT id FROM sales.contacts
            )
            SELECT * FROM cte JOIN secondary_cte ON cte.id = secondary_cte.id
            SQL;

        $result = $this->scanner()->scan($sql);

        self::assertFalse($result['dynamic_sql_unverifiable']);
        self::assertSame(['cte', 'secondary_cte'], $result['cte_names']);
        self::assertSame([
            ['schema' => 'sales', 'table' => 'deals', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'contacts', 'access' => 'READ'],
        ], $result['tables']);
    }

    public function test_skips_comments_nested_block_comments_and_dollar_quoted_literals(): void
    {
        $sql = <<<'SQL'
            -- SELECT * FROM ghost.line_comment_table
            /* outer comment
               /* nested comment SELECT * FROM ghost.nested_table */
               still comment FROM ghost.outer_table
            */
            SELECT
                'SELECT * FROM ghost.single_quoted',
                E'escaped \' FROM ghost.e_quoted',
                $$SELECT * FROM ghost.dollar_quoted$$,
                $tag$SELECT * FROM ghost.tagged_dollar_quoted$tag$
            FROM "Sales"."Deals"
            SQL;

        $result = $this->scanner()->scan($sql);

        self::assertFalse($result['dynamic_sql_unverifiable']);
        self::assertSame([
            ['schema' => 'Sales', 'table' => 'Deals', 'access' => 'READ'],
        ], $result['tables']);
    }

    public function test_suppresses_false_from_clauses_and_filters_srfs_and_system_schemas(): void
    {
        $sql = <<<'SQL'
            SELECT
                EXTRACT(EPOCH FROM created_at) AS epoch_ts,
                TRIM(BOTH 'x' FROM name) AS trimmed_name,
                SUBSTRING(title FROM 1 FOR 10) AS short_title,
                OVERLAY(code PLACING 'Z' FROM 2 FOR 1) AS masked_code,
                POSITION('a' IN code) AS pos
            FROM sales.deals d
            CROSS JOIN LATERAL unnest(ARRAY[1, 2, 3]) AS u(val)
            CROSS JOIN generate_series(1, 5) AS gs(n)
            CROSS JOIN jsonb_array_elements(d.payload) AS elem
            LEFT JOIN pg_catalog.pg_class pc ON pc.relname = d.code
            LEFT JOIN information_schema.tables it ON it.table_name = d.code
            WHERE d.owner_id IS DISTINCT FROM d.creator_id
              AND d.stage_id IS NOT DISTINCT FROM d.previous_stage_id
            SQL;

        $result = $this->scanner()->scan($sql);

        self::assertFalse($result['dynamic_sql_unverifiable']);
        self::assertSame([
            ['schema' => 'sales', 'table' => 'deals', 'access' => 'READ'],
        ], $result['tables']);
    }

    public function test_marks_dynamic_sql_and_unrecognizable_queries_as_unverifiable_fail_closed(): void
    {
        $dynamicCases = [
            'dynamic EXECUTE format' => "EXECUTE format('SELECT * FROM %I.%I', schema_name, table_name)",
            'placeholder in FROM position' => 'SELECT * FROM ? WHERE id = 1',
            'named placeholder in FROM position' => 'SELECT * FROM :target_table WHERE id = 1',
            'dollar parameter in FROM position' => 'SELECT * FROM $1 WHERE id = 1',
            'interpolated braces in FROM' => 'SELECT * FROM {$table} WHERE id = 1',
            'table name concatenation' => "SELECT * FROM sales.deals || '_2026'",
            'unterminated nested comment' => 'SELECT * FROM sales.deals /* outer /* inner */',
            'unterminated dollar quote' => 'SELECT $$unterminated FROM sales.deals',
            'unicode escaped identifier' => 'SELECT * FROM U&"sales".deals',
            'unrecognized garbage' => 'NOT_A_VALID_SQL_STATEMENT ### ???',
            'empty sql' => '   ',
        ];

        foreach ($dynamicCases as $label => $sql) {
            $result = $this->scanner()->scan($sql);
            self::assertTrue(
                $result['dynamic_sql_unverifiable'],
                sprintf('Expected dynamic_sql_unverifiable=true for case "%s": %s', $label, $sql),
            );
        }
    }

    public function test_parses_parenthesized_joins_comma_after_join_and_forward_recursive_cte_siblings(): void
    {
        $parenthesizedJoin = $this->scanner()->scan(
            'SELECT * FROM (sales.report_a JOIN sales.report_b ON true)',
        );
        self::assertFalse($parenthesizedJoin['dynamic_sql_unverifiable']);
        self::assertSame([
            ['schema' => 'sales', 'table' => 'report_a', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'report_b', 'access' => 'READ'],
        ], $parenthesizedJoin['tables']);

        $nestedParenJoin = $this->scanner()->scan(
            'SELECT * FROM ((sales.report_a JOIN sales.report_b ON true) LEFT JOIN sales.report_c ON true) AS j, sales.report_d',
        );
        self::assertFalse($nestedParenJoin['dynamic_sql_unverifiable']);
        self::assertSame([
            ['schema' => 'sales', 'table' => 'report_a', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'report_b', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'report_c', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'report_d', 'access' => 'READ'],
        ], $nestedParenJoin['tables']);

        $commaAfterJoin = $this->scanner()->scan(
            'SELECT * FROM sales.a JOIN sales.b ON sales.a.id IN (1, 2) AND EXISTS (SELECT 1 FROM sales.nested_sub), sales.c WHERE sales.a.x = 1 ORDER BY sales.a.id, sales.c.id',
        );
        self::assertFalse($commaAfterJoin['dynamic_sql_unverifiable']);
        self::assertSame([
            ['schema' => 'sales', 'table' => 'a', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'b', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'nested_sub', 'access' => 'READ'],
            ['schema' => 'sales', 'table' => 'c', 'access' => 'READ'],
        ], $commaAfterJoin['tables']);

        $forwardRecursive = $this->scanner()->scan(<<<'SQL'
            WITH RECURSIVE
                cte_a AS (SELECT id FROM cte_b),
                cte_b AS (SELECT id FROM sales.deals)
            SELECT * FROM cte_a
            SQL);
        self::assertFalse($forwardRecursive['dynamic_sql_unverifiable']);
        self::assertSame(['cte_a', 'cte_b'], $forwardRecursive['cte_names']);
        self::assertSame([
            ['schema' => 'sales', 'table' => 'deals', 'access' => 'READ'],
        ], $forwardRecursive['tables']);
    }
}
