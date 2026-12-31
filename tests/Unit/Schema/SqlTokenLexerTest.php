<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Flex\Schema\Analysis\SqlTokenLexer;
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

    public function test_handles_nested_comments_escape_strings_and_dollar_quotes_against_smuggling(): void
    {
        $payloadA = "COMMENT ON TABLE t IS \$\$it's\$\$; DROP TABLE users; -- '";
        $stmtsA = SqlTokenLexer::splitStatements(SqlTokenLexer::tokenize($payloadA));
        self::assertCount(2, $stmtsA);
        self::assertSame(['DROP', 'TABLE', 'USERS'], array_column($stmtsA[1], 'upper'));

        $payloadTagged = "COMMENT ON TABLE t IS \$fn\$it's\$fn\$; DROP TABLE users; -- '";
        $stmtsTagged = SqlTokenLexer::splitStatements(SqlTokenLexer::tokenize($payloadTagged));
        self::assertCount(2, $stmtsTagged);
        self::assertSame(['DROP', 'TABLE', 'USERS'], array_column($stmtsTagged[1], 'upper'));

        $payloadB = "COMMENT ON TABLE t IS E'\\''; DROP TABLE users; -- '";
        $stmtsB = SqlTokenLexer::splitStatements(SqlTokenLexer::tokenize($payloadB));
        self::assertCount(2, $stmtsB);
        self::assertSame(['DROP', 'TABLE', 'USERS'], array_column($stmtsB[1], 'upper'));

        $payloadC = "/* /* */ ' */ DROP TABLE users; -- '";
        $stmtsC = SqlTokenLexer::splitStatements(SqlTokenLexer::tokenize($payloadC));
        self::assertCount(1, $stmtsC);
        self::assertSame(['DROP', 'TABLE', 'USERS'], array_column($stmtsC[0], 'upper'));

        // Positional parameters remain symbol '$' + number '1'.
        $paramTokens = SqlTokenLexer::tokenize('SELECT $1, $2');
        self::assertSame(['word', 'symbol', 'number', 'symbol', 'symbol', 'number'], array_column($paramTokens, 'type'));
    }

    public function test_emits_unterminated_token_for_unclosed_literals_and_comments(): void
    {
        foreach ([
            "SELECT 'unterminated",
            "SELECT E'unterminated\\",
            'SELECT "unterminated',
            '/* /* nested unclosed */',
            'SELECT $$unclosed',
            'SELECT $tag$unclosed$$',
        ] as $sql) {
            $types = array_column(SqlTokenLexer::tokenize($sql), 'type');
            self::assertContains('unterminated', $types, "Expected unterminated token for: {$sql}");
        }
    }
}
