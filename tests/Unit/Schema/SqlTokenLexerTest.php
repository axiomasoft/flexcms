<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use FlexCMS\Delivery\Schema\SqlTokenLexer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SqlTokenLexer::class)]
final class SqlTokenLexerTest extends TestCase
{
    public function test_strips_line_and_block_comments_and_uppercases_words_and_idents(): void
    {
        $sql = <<<'SQL'
        -- DROP TABLE ignored_comment;
        /* CREATE TABLE also_ignored (id int); */
        create table "my""table" (id int default 42);
        SQL;

        $tokens = SqlTokenLexer::tokenize($sql);
        $values = array_column($tokens, 'value');
        $types = array_column($tokens, 'type');

        self::assertSame(['create', 'table', 'my"table', '(', 'id', 'int', 'default', '42', ')'], array_slice($values, 0, 9));
        self::assertSame(['word', 'word', 'ident', 'symbol', 'word', 'word', 'word', 'number', 'symbol', 'symbol'], $types);
        self::assertSame('MY"TABLE', $tokens[2]['upper']);
    }

    public function test_handles_escaped_single_quoted_strings_without_treating_content_as_keywords(): void
    {
        $tokens = SqlTokenLexer::tokenize("SELECT 'it''s; DROP TABLE x' AS label;");

        self::assertSame('string', $tokens[1]['type']);
        self::assertSame("it's; DROP TABLE x", $tokens[1]['value']);
        self::assertSame('', $tokens[1]['upper']);

        $statements = SqlTokenLexer::splitStatements($tokens);
        self::assertCount(1, $statements);
    }

    public function test_splits_statements_only_at_top_level_semicolons(): void
    {
        $sql = 'CREATE TABLE a (id int CHECK (1 = 1)); CREATE FUNCTION f() AS (SELECT 1; SELECT 2); ALTER TABLE a ADD x text';
        $statements = SqlTokenLexer::splitStatements(SqlTokenLexer::tokenize($sql));

        self::assertCount(3, $statements);
        self::assertSame('CREATE', $statements[0][0]['upper']);
        self::assertSame('CREATE', $statements[1][0]['upper']);
        self::assertSame('ALTER', $statements[2][0]['upper']);
    }

    public function test_ignores_empty_statements_from_consecutive_semicolons(): void
    {
        $statements = SqlTokenLexer::splitStatements(SqlTokenLexer::tokenize(';;; SELECT 1;; ;'));

        self::assertCount(1, $statements);
        self::assertSame('SELECT', $statements[0][0]['upper']);
    }
}
