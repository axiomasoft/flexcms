<?php

declare(strict_types=1);

namespace Flex\Kernel\Sql;

use Flex\Kernel\Database\Sql\SqlStatementAnalysis;
use Flex\Kernel\Database\Sql\SqlStatementAnalyzer;
use Flex\Kernel\Database\Sql\SqlTableReference;

final class SqlLexer
{
    /**
     * @return list<string>
     */
    public static function tokenize(string $sql): array
    {
        return SqlStatementAnalyzer::tokenize($sql);
    }

    public static function analyze(string $sql): SqlStatementAnalysis
    {
        return SqlStatementAnalyzer::analyze($sql);
    }

    /**
     * @return list<SqlTableReference>
     */
    public static function extractTargetRelations(string|SqlStatementAnalysis $sql): array
    {
        $analysis = is_string($sql) ? SqlStatementAnalyzer::analyze($sql) : $sql;

        return $analysis->tableReferences;
    }

    /**
     * @return list<string>
     */
    public static function extractMutatedColumns(string|SqlStatementAnalysis $sql): array
    {
        $analysis = is_string($sql) ? SqlStatementAnalyzer::analyze($sql) : $sql;

        $columns = [];
        foreach ($analysis->mutations as $mutation) {
            foreach ($mutation->columns as $column) {
                $columns[$column] = true;
            }
        }

        return array_keys($columns);
    }
}
