<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Database\DirectStateMutationException;
use FlexCMS\Kernel\Database\Sql\SqlStatementAnalyzer;
use FlexCMS\Kernel\Database\Sql\SqlTableReference;
use FlexCMS\Kernel\Sql\SqlLexer;
use PHPUnit\Framework\TestCase;

final class SqlStatementAnalyzerTest extends TestCase
{
    public function test_extracts_relations_and_mutations_for_update_upsert_merge_delete_and_joins(): void
    {
        $update = SqlStatementAnalyzer::analyze(
            "UPDATE schema.tbl AS t SET (status, stage_id) = ('won', 2), tags[1] = 'vip' FROM aux.lookup l WHERE t.id = l.id",
        );
        self::assertSame(['schema.tbl', 'aux.lookup'], array_map(static fn (SqlTableReference $r): string => $r->qualified(), $update->tableReferences));
        self::assertSame(['update', 'from'], array_map(static fn (SqlTableReference $r): string => $r->clause, $update->tableReferences));
        self::assertCount(1, $update->mutations);
        self::assertSame('schema.tbl', $update->mutations[0]->qualified());
        self::assertSame(['status', 'stage_id', 'tags'], $update->mutations[0]->columns);

        $upsert = SqlStatementAnalyzer::analyze(
            'INSERT INTO "s"."t" (id, status) VALUES (1, \'open\') ON CONFLICT (id) DO UPDATE SET "status" = EXCLUDED.status',
        );
        self::assertCount(1, $upsert->tableReferences);
        self::assertSame('s.t', $upsert->tableReferences[0]->qualified());
        self::assertSame('into', $upsert->tableReferences[0]->clause);
        self::assertCount(1, $upsert->mutations);
        self::assertSame('s.t', $upsert->mutations[0]->qualified());
        self::assertSame(['status'], $upsert->mutations[0]->columns);

        $merge = SqlStatementAnalyzer::analyze(
            "MERGE INTO ONLY s.t AS target USING src ON target.id = src.id WHEN MATCHED THEN UPDATE SET state = 'x'",
        );
        self::assertCount(1, $merge->tableReferences);
        self::assertSame('s.t', $merge->tableReferences[0]->qualified());
        self::assertSame('merge', $merge->tableReferences[0]->clause);
        self::assertCount(1, $merge->mutations);
        self::assertSame('s.t', $merge->mutations[0]->qualified());
        self::assertSame(['state'], $merge->mutations[0]->columns);

        $delete = SqlStatementAnalyzer::analyze('DELETE FROM ONLY s.t WHERE id = 1');
        self::assertCount(1, $delete->tableReferences);
        self::assertSame('s.t', $delete->tableReferences[0]->qualified());
        self::assertSame('delete', $delete->tableReferences[0]->clause);
        self::assertSame([], $delete->mutations);

        $joins = SqlStatementAnalyzer::analyze(
            'SELECT * FROM a, ONLY s.b AS b_alias JOIN LATERAL s.c ON true JOIN unnest(ARRAY[1,2]) AS u ON true JOIN pg_catalog.jsonb_each(b_alias.doc) ON true',
        );
        self::assertSame(['a', 's.b', 's.c'], array_map(static fn (SqlTableReference $r): string => $r->qualified(), $joins->tableReferences));
        self::assertSame(['from', 'from', 'join'], array_map(static fn (SqlTableReference $r): string => $r->clause, $joins->tableReferences));

        $ddlLike = SqlStatementAnalyzer::analyze('TRUNCATE TABLE ONLY s.archive; LOCK TABLE s.locks IN ACCESS EXCLUSIVE MODE; COPY s.export TO STDOUT');
        self::assertSame(['s.archive', 's.locks', 's.export'], array_map(static fn (SqlTableReference $r): string => $r->qualified(), $ddlLike->tableReferences));
        self::assertSame(['truncate', 'lock', 'copy'], array_map(static fn (SqlTableReference $r): string => $r->clause, $ddlLike->tableReferences));
    }

    public function test_inspects_nested_and_chained_cte_bodies_while_excluding_cte_names_from_table_references(): void
    {
        $sql = <<<'SQL'
            WITH RECURSIVE outer_cte (id) AS MATERIALIZED (
                WITH inner_cte AS NOT MATERIALIZED (
                    SELECT id FROM sales.leads WHERE archived_at IS NULL
                )
                UPDATE sales.deals SET status = 'won'
                FROM inner_cte
                WHERE sales.deals.lead_id = inner_cte.id
                RETURNING sales.deals.id
            ),
            second_cte AS (
                INSERT INTO sales.audit_log (id, note) VALUES (1, 'ok')
                ON CONFLICT (id) DO UPDATE SET note = EXCLUDED.note
                RETURNING id
            )
            SELECT * FROM outer_cte JOIN second_cte ON outer_cte.id = second_cte.id
            SQL;

        $analysis = SqlStatementAnalyzer::analyze($sql);

        self::assertSame(['outer_cte', 'inner_cte', 'second_cte'], $analysis->cteNames);
        self::assertSame(
            ['sales.leads', 'sales.deals', 'sales.audit_log'],
            array_map(static fn (SqlTableReference $r): string => $r->qualified(), $analysis->tableReferences),
        );
        self::assertCount(2, $analysis->mutations);
        self::assertSame('sales.deals', $analysis->mutations[0]->qualified());
        self::assertSame(['status'], $analysis->mutations[0]->columns);
        self::assertSame('sales.audit_log', $analysis->mutations[1]->qualified());
        self::assertSame(['note'], $analysis->mutations[1]->columns);
    }

    public function test_sql_lexer_facade_delegates_to_single_pass_analyzer(): void
    {
        $sql = "UPDATE sales.deals SET status = 'won', stage_id = '2', status = 'won' WHERE id = '1'";
        $tokens = SqlLexer::tokenize($sql);
        self::assertSame('update', $tokens[0]);

        $analysis = SqlLexer::analyze($sql);
        self::assertCount(1, SqlLexer::extractTargetRelations($sql));
        self::assertSame($analysis->tableReferences, SqlLexer::extractTargetRelations($analysis));
        self::assertSame(['status', 'stage_id'], SqlLexer::extractMutatedColumns($sql));
        self::assertSame(['status', 'stage_id'], SqlLexer::extractMutatedColumns($analysis));
    }

    public function test_ignores_function_from_clauses_and_distinct_from_predicates(): void
    {
        $sql = <<<'SQL'
            SELECT
                EXTRACT(EPOCH FROM created_at) AS ts,
                TRIM(BOTH 'x' FROM status) AS trimmed,
                SUBSTRING(COALESCE(title, fallback_title) FROM 1 FOR 4) AS sub,
                OVERLAY(code PLACING 'X' FROM 2 FOR 1) AS ov,
                /* outer /* nested comment FROM fake_table */ still comment */ 1 AS ok
            FROM sales.deals
            WHERE scope_id IS NOT DISTINCT FROM parent_scope_id
            SQL;

        $analysis = SqlStatementAnalyzer::analyze($sql);
        self::assertCount(1, $analysis->tableReferences);
        self::assertSame('sales.deals', $analysis->tableReferences[0]->qualified());
        self::assertSame([], $analysis->mutations);
    }

    public function test_rejects_unicode_escaped_identifiers_and_unterminated_comments_or_dollar_quotes(): void
    {
        $malformed = [
            'UPDATE sales.deals SET U&"status" = \'won\'',
            'SELECT * FROM U&"sales".deals',
            'SELECT * FROM sales.deals /* outer /* inner */',
            'SELECT $$unterminated dollar string FROM sales.deals',
            'SELECT $tag$unterminated tagged string $other$ FROM sales.deals',
        ];

        foreach ($malformed as $sql) {
            try {
                SqlStatementAnalyzer::analyze($sql);
                self::fail('Expected DirectStateMutationException for SQL: '.$sql);
            } catch (DirectStateMutationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_preserves_double_quoted_identifier_case_while_lowercasing_unquoted(): void
    {
        $analysis = SqlStatementAnalyzer::analyze(
            'UPDATE "MySchema"."MyTable" SET status = \'closed\' FROM MySchema.MyTable',
        );

        self::assertCount(2, $analysis->tableReferences);
        self::assertSame('MySchema', $analysis->tableReferences[0]->schema);
        self::assertSame('MyTable', $analysis->tableReferences[0]->table);
        self::assertSame('MySchema.MyTable', $analysis->tableReferences[0]->qualified());
        self::assertSame('myschema', $analysis->tableReferences[1]->schema);
        self::assertSame('mytable', $analysis->tableReferences[1]->table);
        self::assertSame('myschema.mytable', $analysis->tableReferences[1]->qualified());

        self::assertCount(1, $analysis->mutations);
        self::assertSame('MySchema.MyTable', $analysis->mutations[0]->qualified());
        self::assertSame(['status'], $analysis->mutations[0]->columns);
    }

    public function test_captures_all_set_columns_past_case_when_end_expressions(): void
    {
        $update = SqlStatementAnalyzer::analyze(
            "UPDATE sales.deals SET a = CASE WHEN x THEN 1 ELSE 2 END, b = CASE y WHEN 1 THEN CASE WHEN z THEN 3 ELSE 4 END ELSE 5 END, status = 'closed' WHERE id = 1",
        );
        self::assertCount(1, $update->mutations);
        self::assertSame(['a', 'b', 'status'], $update->mutations[0]->columns);

        $merge = SqlStatementAnalyzer::analyze(
            "MERGE INTO sales.deals d USING src s ON d.id = s.id WHEN MATCHED THEN UPDATE SET a = CASE WHEN s.flag THEN 1 ELSE 2 END, status = 'closed' WHEN NOT MATCHED THEN INSERT (id) VALUES (s.id)",
        );
        self::assertCount(1, $merge->mutations);
        self::assertSame(['a', 'status'], $merge->mutations[0]->columns);
    }

    public function test_walks_comma_from_past_set_returning_functions_and_extracts_all_truncate_lock_tables(): void
    {
        $fromSql = <<<'SQL'
            SELECT *
            FROM unnest(ARRAY[1, 2]) AS u(val),
                 sales.alpha,
                 pg_catalog.jsonb_each(doc) WITH ORDINALITY AS j(k, v, ord),
                 (SELECT id FROM sales.nested_only) sub,
                 sales.beta
            SQL;
        $fromAnalysis = SqlStatementAnalyzer::analyze($fromSql);
        self::assertSame(
            ['sales.alpha', 'sales.beta', 'sales.nested_only'],
            array_map(static fn (SqlTableReference $r): string => $r->qualified(), $fromAnalysis->tableReferences),
        );

        $ddlAnalysis = SqlStatementAnalyzer::analyze(
            'TRUNCATE TABLE ONLY s.t1, s.t2 *, t3 RESTART IDENTITY; LOCK TABLE ONLY s.l1, s.l2 IN ACCESS EXCLUSIVE MODE',
        );
        self::assertSame(
            ['s.t1', 's.t2', 't3', 's.l1', 's.l2'],
            array_map(static fn (SqlTableReference $r): string => $r->qualified(), $ddlAnalysis->tableReferences),
        );
        self::assertSame(
            ['truncate', 'truncate', 'truncate', 'lock', 'lock'],
            array_map(static fn (SqlTableReference $r): string => $r->clause, $ddlAnalysis->tableReferences),
        );
    }

    public function test_cte_names_are_resolved_strictly_within_their_query_scope(): void
    {
        $sql = <<<'SQL'
            WITH outer_cte AS (
                WITH inner_cte AS (
                    SELECT id FROM sales.leads
                )
                SELECT id FROM inner_cte
            ),
            "MyCte" AS (
                SELECT 1
            )
            SELECT * FROM outer_cte
            JOIN inner_cte ON true
            JOIN "MyCte" ON true
            JOIN mycte ON true;
            SELECT * FROM outer_cte
            SQL;

        $analysis = SqlStatementAnalyzer::analyze($sql);

        self::assertSame(
            ['sales.leads', 'inner_cte', 'mycte', 'outer_cte'],
            array_map(static fn (SqlTableReference $r): string => $r->qualified(), $analysis->tableReferences),
        );
    }

    public function test_cte_names_are_only_filtered_in_read_positions_not_dml_write_targets(): void
    {
        $update = SqlStatementAnalyzer::analyze(
            "WITH deals AS (SELECT 1 AS id) UPDATE deals SET status = 'won' FROM deals d WHERE deals.id = d.id",
        );
        self::assertSame(['deals'], array_map(static fn (SqlTableReference $r): string => $r->qualified(), $update->tableReferences));
        self::assertSame(['update'], array_map(static fn (SqlTableReference $r): string => $r->clause, $update->tableReferences));
        self::assertCount(1, $update->mutations);
        self::assertSame('deals', $update->mutations[0]->qualified());

        $delete = SqlStatementAnalyzer::analyze(
            'WITH deals AS (SELECT 1 AS id) DELETE FROM deals USING deals d WHERE deals.id = d.id',
        );
        self::assertSame(['deals'], array_map(static fn (SqlTableReference $r): string => $r->qualified(), $delete->tableReferences));
        self::assertSame(['delete'], array_map(static fn (SqlTableReference $r): string => $r->clause, $delete->tableReferences));

        $insert = SqlStatementAnalyzer::analyze(
            'WITH deals AS (SELECT 1 AS id) INSERT INTO deals (id) SELECT id FROM deals ON CONFLICT (id) DO UPDATE SET status = EXCLUDED.status',
        );
        self::assertSame(['deals'], array_map(static fn (SqlTableReference $r): string => $r->qualified(), $insert->tableReferences));
        self::assertSame(['into'], array_map(static fn (SqlTableReference $r): string => $r->clause, $insert->tableReferences));
        self::assertCount(1, $insert->mutations);
        self::assertSame('deals', $insert->mutations[0]->qualified());

        $merge = SqlStatementAnalyzer::analyze(
            "WITH deals AS (SELECT 1 AS id) MERGE INTO deals d USING deals s ON d.id = s.id WHEN MATCHED THEN UPDATE SET status = 'won'",
        );
        self::assertSame(['deals'], array_map(static fn (SqlTableReference $r): string => $r->qualified(), $merge->tableReferences));
        self::assertSame(['merge'], array_map(static fn (SqlTableReference $r): string => $r->clause, $merge->tableReferences));
        self::assertCount(1, $merge->mutations);
        self::assertSame('deals', $merge->mutations[0]->qualified());
    }
}
