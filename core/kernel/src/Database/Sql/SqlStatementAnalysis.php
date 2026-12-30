<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database\Sql;

final readonly class SqlStatementAnalysis
{
    /**
     * @param  list<string>  $cteNames
     * @param  list<SqlTableReference>  $tableReferences
     * @param  list<SqlColumnMutation>  $mutations
     */
    public function __construct(
        public array $cteNames,
        public array $tableReferences,
        public array $mutations,
    ) {}
}
