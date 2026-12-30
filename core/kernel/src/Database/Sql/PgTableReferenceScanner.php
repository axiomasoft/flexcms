<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database\Sql;

/**
 * Pure-PHP PostgreSQL table-reference and access-mode scanner.
 *
 * Extracts qualified/unqualified table references with READ/WRITE/DDL classification,
 * handles nested block comments, standard/E-escaped/dollar-quoted string literals,
 * scoped CTE declarations (recursively scanning CTE bodies), false-FROM suppression,
 * SRF and system-schema filtering, and fail-closed dynamic SQL detection.
 */
final readonly class PgTableReferenceScanner
{
    private const string TOKEN_PATTERN = <<<'REGEX'
        ~\G(?:\s+|--[^\r\n]*|/\*|[Uu]&"(?:""|[^"]++)*+"|[Uu]&'(?:''|[^\']++)*+'|[Ee]'(?:\\.|''|[^'\\]++)*+'|'(?:''|[^\']++)*+'|"(?:""|[^"]++)*+"|\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\$|\$[0-9]+|:[a-zA-Z_][a-zA-Z_0-9]*|\|\||::|[a-zA-Z_\x80-\xff][a-zA-Z_0-9$\x80-\xff]*|.)~s
        REGEX;

    /** @var array<string, true> */
    private const array SYSTEM_SCHEMAS = [
        'pg_catalog' => true,
        'information_schema' => true,
        'pg_toast' => true,
    ];

    /** @var array<string, true> */
    private const array RECOGNIZED_STATEMENT_STARTS = [
        'select' => true,
        'with' => true,
        'insert' => true,
        'update' => true,
        'delete' => true,
        'merge' => true,
        'create' => true,
        'alter' => true,
        'drop' => true,
        'truncate' => true,
        'grant' => true,
        'revoke' => true,
        'copy' => true,
        'lock' => true,
        'table' => true,
        'values' => true,
        'refresh' => true,
        'comment' => true,
        'explain' => true,
        'analyze' => true,
        'analyse' => true,
        'vacuum' => true,
        'reindex' => true,
        'set' => true,
        'reset' => true,
        'show' => true,
        'begin' => true,
        'start' => true,
        'commit' => true,
        'end' => true,
        'rollback' => true,
        'savepoint' => true,
        'release' => true,
        'do' => true,
        'call' => true,
        'prepare' => true,
        'deallocate' => true,
        'discard' => true,
        'declare' => true,
        'fetch' => true,
        'close' => true,
        'listen' => true,
        'notify' => true,
        'unlisten' => true,
        'security' => true,
        'reassign' => true,
        'cluster' => true,
        'checkpoint' => true,
    ];

    /** @var array<string, true> */
    private const array FROM_SUPPRESSING_FUNCTIONS = [
        'extract' => true,
        'trim' => true,
        'substring' => true,
        'overlay' => true,
        'position' => true,
    ];

    /** @var array<string, true> */
    private const array NON_TABLE_GRANT_OBJECTS = [
        'schema' => true,
        'database' => true,
        'function' => true,
        'functions' => true,
        'procedure' => true,
        'procedures' => true,
        'routine' => true,
        'routines' => true,
        'sequence' => true,
        'sequences' => true,
        'type' => true,
        'domain' => true,
        'tablespace' => true,
        'language' => true,
        'large' => true,
        'foreign' => true,
        'parameter' => true,
        'all' => true,
    ];

    /** @var array<string, true> */
    private const array CLAUSE_STOP_KEYWORDS = [
        'where' => true,
        'join' => true,
        'inner' => true,
        'left' => true,
        'right' => true,
        'full' => true,
        'cross' => true,
        'natural' => true,
        'on' => true,
        'using' => true,
        'group' => true,
        'order' => true,
        'having' => true,
        'limit' => true,
        'offset' => true,
        'fetch' => true,
        'union' => true,
        'intersect' => true,
        'except' => true,
        'returning' => true,
        'set' => true,
        'values' => true,
        'into' => true,
        'for' => true,
        'window' => true,
        'with' => true,
        'tablesample' => true,
        'when' => true,
        'then' => true,
        'else' => true,
        'end' => true,
        'to' => true,
        'from' => true,
        'cascade' => true,
        'restrict' => true,
        'restart' => true,
        'continue' => true,
        'in' => true,
        'nowait' => true,
        ';' => true,
        ')' => true,
        ',' => true,
    ];

    /** @var array<string, true> */
    private const array RESERVED_NON_TABLE_KEYWORDS = [
        'select' => true,
        'from' => true,
        'where' => true,
        'join' => true,
        'into' => true,
        'values' => true,
        'set' => true,
        'on' => true,
        'using' => true,
        'group' => true,
        'order' => true,
        'having' => true,
        'limit' => true,
        'offset' => true,
        'union' => true,
        'intersect' => true,
        'except' => true,
        'returning' => true,
        'with' => true,
        'as' => true,
        'and' => true,
        'or' => true,
        'not' => true,
        'null' => true,
        'true' => true,
        'false' => true,
        'case' => true,
        'when' => true,
        'then' => true,
        'else' => true,
        'end' => true,
        'distinct' => true,
        'all' => true,
        'only' => true,
        'lateral' => true,
        'default' => true,
    ];

    /** @var array<string, true> */
    private const array FROM_END_KEYWORDS = [
        'where' => true,
        'group' => true,
        'having' => true,
        'window' => true,
        'union' => true,
        'intersect' => true,
        'except' => true,
        'order' => true,
        'limit' => true,
        'offset' => true,
        'fetch' => true,
        'for' => true,
        'returning' => true,
        'set' => true,
    ];

    /**
     * Scans a PostgreSQL SQL string and extracts all table references with access modes.
     *
     * @return array{
     *   tables: list<array{schema: ?string, table: string, access: 'READ'|'WRITE'|'DDL'}>,
     *   cte_names: list<string>,
     *   dynamic_sql_unverifiable: bool,
     * }
     */
    #[\NoDiscard]
    public function scan(string $sql): array
    {
        $tokenized = $this->tokenize($sql);
        if ($tokenized['unverifiable']) {
            return [
                'tables' => [],
                'cte_names' => [],
                'dynamic_sql_unverifiable' => true,
            ];
        }

        $tokens = $tokenized['tokens'];
        $count = count($tokens);
        if ($count === 0) {
            return [
                'tables' => [],
                'cte_names' => [],
                'dynamic_sql_unverifiable' => true,
            ];
        }

        $unverifiable = false;
        /** @var array<string, array{schema: ?string, table: string, access: 'READ'|'WRITE'|'DDL'}> $tables */
        $tables = [];
        /** @var array<string, true> $cteNames */
        $cteNames = [];

        $addTable = static function (?string $schema, string $table, string $access) use (&$tables): void {
            if ($schema !== null && isset(self::SYSTEM_SCHEMAS[strtolower($schema)])) {
                return;
            }
            $key = ($schema ?? '')."\0".$table."\0".$access;
            if (! isset($tables[$key])) {
                /** @var 'READ'|'WRITE'|'DDL' $access */
                $tables[$key] = [
                    'schema' => $schema,
                    'table' => $table,
                    'access' => $access,
                ];
            }
        };

        /** @var list<array{isFromFunction: bool, inWithList: bool, isRecursive: bool, cteScopeDepth: int, pendingCte: ?string, inFromClause: bool}> $parenStack */
        $parenStack = [];
        $topLevelInFrom = false;
        /** @var non-empty-list<array{depth: int, ctes: array<string, true>}> $scopeStack */
        $scopeStack = [['depth' => 0, 'ctes' => []]];

        $isInFrom = static function () use (&$parenStack, &$topLevelInFrom): bool {
            if ($parenStack === []) {
                return $topLevelInFrom;
            }

            return $parenStack[array_key_last($parenStack)]['inFromClause'];
        };

        $setInFrom = static function (bool $active) use (&$parenStack, &$topLevelInFrom): void {
            if ($parenStack === []) {
                $topLevelInFrom = $active;
            } else {
                $parenStack[array_key_last($parenStack)]['inFromClause'] = $active;
            }
        };

        $parseFromItem = function (int $pos) use ($tokens, $count, &$parenStack, &$scopeStack, &$unverifiable, $addTable): int {
            while ($pos < $count) {
                while ($pos < $count && ($tokens[$pos] === 'only' || $tokens[$pos] === 'lateral')) {
                    $pos++;
                }

                if (
                    ($tokens[$pos] ?? null) === 'rows'
                    && ($tokens[$pos + 1] ?? null) === 'from'
                    && ($tokens[$pos + 2] ?? null) === '('
                ) {
                    $after = $this->skipBalancedParens($tokens, $pos + 2);

                    return $this->skipFromItemSuffix($tokens, $after);
                }

                if (($tokens[$pos] ?? null) === '(') {
                    $probe = $pos;
                    while ($probe < $count && $tokens[$probe] === '(') {
                        $probe++;
                    }
                    $probeTok = $tokens[$probe] ?? null;
                    if (in_array($probeTok, ['select', 'with', 'values', 'table'], true)) {
                        $parenStack[] = [
                            'isFromFunction' => false,
                            'inWithList' => false,
                            'isRecursive' => false,
                            'cteScopeDepth' => 0,
                            'pendingCte' => null,
                            'inFromClause' => false,
                        ];

                        return $pos + 1;
                    }

                    $parenStack[] = [
                        'isFromFunction' => false,
                        'inWithList' => false,
                        'isRecursive' => false,
                        'cteScopeDepth' => 0,
                        'pendingCte' => null,
                        'inFromClause' => true,
                    ];
                    $pos++;

                    continue;
                }

                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: true);
                if ($bad) {
                    $unverifiable = true;

                    return max($pos + 1, $next);
                }
                if ($ref !== null) {
                    if (! $this->isFilteredCte($scopeStack, $ref['schema'], $ref['table'])) {
                        $addTable($ref['schema'], $ref['table'], 'READ');
                    }
                    if (($tokens[$next] ?? null) === '||') {
                        $unverifiable = true;
                    }

                    return $this->skipFromItemSuffix($tokens, $next);
                }
                if (($tokens[$next] ?? null) === '(') {
                    return $next;
                }

                $unverifiable = true;

                return max($pos + 1, $next);
            }

            $unverifiable = true;

            return $pos;
        };

        $atStatementStart = true;
        $alterDefaultPrivileges = false;
        $i = 0;

        while ($i < $count) {
            $tok = $tokens[$i];

            if ($tok === ';') {
                if ($parenStack === []) {
                    $scopeStack = [['depth' => 0, 'ctes' => []]];
                    $topLevelInFrom = false;
                    $atStatementStart = true;
                }
                $i++;

                continue;
            }

            if ($atStatementStart && $parenStack === []) {
                $atStatementStart = false;
                $alterDefaultPrivileges = $tok === 'alter'
                    && ($tokens[$i + 1] ?? null) === 'default'
                    && ($tokens[$i + 2] ?? null) === 'privileges';
                if ($tok === 'execute') {
                    $unverifiable = true;
                    $i++;

                    continue;
                }
                if (! isset(self::RECOGNIZED_STATEMENT_STARTS[$tok]) && $tok !== '(') {
                    $unverifiable = true;
                }
            }

            // Detect inline template/dynamic placeholders outside quotes
            if ($tok === '{' || $tok === '}' || $tok === '?' && $this->isInRelationPosition($tokens, $i)) {
                $unverifiable = true;
            }

            // Statement-level dynamic EXECUTE (ignore CREATE TRIGGER ... EXECUTE FUNCTION/PROCEDURE)
            if ($tok === 'execute') {
                $nextTok = $tokens[$i + 1] ?? null;
                if ($nextTok !== 'function' && $nextTok !== 'procedure') {
                    $unverifiable = true;
                }
                $i++;

                continue;
            }

            if ($tok === '(') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                $parenStack[] = [
                    'isFromFunction' => $prev !== null && isset(self::FROM_SUPPRESSING_FUNCTIONS[$prev]),
                    'inWithList' => false,
                    'isRecursive' => false,
                    'cteScopeDepth' => 0,
                    'pendingCte' => null,
                    'inFromClause' => false,
                ];
                $i++;

                continue;
            }

            if ($tok === ')') {
                if ($parenStack === []) {
                    $unverifiable = true;
                    $i++;

                    continue;
                }

                $popped = array_pop($parenStack);
                $newDepth = count($parenStack);

                while (count($scopeStack) > 1 && $scopeStack[count($scopeStack) - 1]['depth'] > $newDepth) {
                    array_pop($scopeStack);
                }

                if (($popped['inWithList'] ?? false) === true) {
                    $poppedPending = $popped['pendingCte'] ?? null;
                    $poppedCteDepth = $popped['cteScopeDepth'] ?? 0;
                    if ($poppedPending !== null) {
                        $this->addCteToScope($scopeStack, $poppedCteDepth, $poppedPending);
                    }
                    if (($tokens[$i + 1] ?? null) === ',') {
                        $parsed = $this->parseCteHeader($tokens, $i + 2);
                        if ($parsed !== null) {
                            [$cteName, $bodyOpenParen] = $parsed;
                            $cteNames[$cteName] = true;
                            $poppedRecursive = ($popped['isRecursive'] ?? false) === true;
                            if ($poppedRecursive) {
                                $this->addCteToScope($scopeStack, $poppedCteDepth, $cteName);
                                $pendingCte = null;
                            } else {
                                $pendingCte = $cteName;
                            }
                            $parenStack[] = [
                                'isFromFunction' => false,
                                'inWithList' => true,
                                'isRecursive' => $poppedRecursive,
                                'cteScopeDepth' => $poppedCteDepth,
                                'pendingCte' => $pendingCte,
                                'inFromClause' => false,
                            ];
                            $i = $bodyOpenParen + 1;

                            continue;
                        }
                    }
                }
                $i++;

                continue;
            }

            // 1. CTE declarations: WITH [RECURSIVE] cte_name [(cols)] AS [NOT] [MATERIALIZED] (...)
            if ($tok === 'with') {
                $depth = count($parenStack);
                $pos = $i + 1;
                $isRecursive = ($tokens[$pos] ?? null) === 'recursive';
                if ($isRecursive) {
                    $pos++;
                }
                $parsed = $this->parseCteHeader($tokens, $pos);
                if ($parsed !== null) {
                    [$cteName, $bodyOpenParen] = $parsed;
                    $topScopeIdx = count($scopeStack) - 1;
                    if ($topScopeIdx < 0 || $scopeStack[$topScopeIdx]['depth'] < $depth) {
                        $scopeStack[] = ['depth' => $depth, 'ctes' => []];
                    }
                    $cteNames[$cteName] = true;
                    if ($isRecursive) {
                        $this->addCteToScope($scopeStack, $depth, $cteName);
                        // Pre-register forward sibling CTEs in the same WITH RECURSIVE list
                        $scanOpenParen = $bodyOpenParen;
                        while (true) {
                            $afterBody = $this->skipBalancedParens($tokens, $scanOpenParen);
                            if (($tokens[$afterBody] ?? null) !== ',') {
                                break;
                            }
                            $siblingParsed = $this->parseCteHeader($tokens, $afterBody + 1);
                            if ($siblingParsed === null) {
                                break;
                            }
                            [$siblingName, $siblingOpenParen] = $siblingParsed;
                            $cteNames[$siblingName] = true;
                            $this->addCteToScope($scopeStack, $depth, $siblingName);
                            $scanOpenParen = $siblingOpenParen;
                        }
                        $pendingCte = null;
                    } else {
                        $pendingCte = $cteName;
                    }
                    $parenStack[] = [
                        'isFromFunction' => false,
                        'inWithList' => true,
                        'isRecursive' => $isRecursive,
                        'cteScopeDepth' => $depth,
                        'pendingCte' => $pendingCte,
                        'inFromClause' => false,
                    ];
                    $i = $bodyOpenParen + 1;

                    continue;
                }
                $i++;

                continue;
            }

            // 2. DDL: CREATE TABLE / VIEW / INDEX / POLICY / TRIGGER
            if ($tok === 'create') {
                [$next, $ddlUnverifiable] = $this->parseCreate($tokens, $i, $addTable);
                if ($ddlUnverifiable) {
                    $unverifiable = true;
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 3. DDL: ALTER TABLE / VIEW / POLICY (including ATTACH / DETACH PARTITION)
            if ($tok === 'alter') {
                [$next, $ddlUnverifiable] = $this->parseAlter($tokens, $i, $addTable);
                if ($ddlUnverifiable) {
                    $unverifiable = true;
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 4. DDL: DROP TABLE / VIEW / POLICY / TRIGGER
            if ($tok === 'drop') {
                [$next, $ddlUnverifiable] = $this->parseDrop($tokens, $i, $addTable);
                if ($ddlUnverifiable) {
                    $unverifiable = true;
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 5. DDL: TRUNCATE [TABLE] [ONLY] t1 [, t2 ...]
            if ($tok === 'truncate') {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'table') {
                    $pos++;
                }
                [$pos, $foundAny, $bad] = $this->readTableList($tokens, $pos, 'DDL', $addTable);
                if ($bad || ! $foundAny) {
                    $unverifiable = true;
                }
                $i = max($i + 1, $pos);

                continue;
            }

            // 6. DDL: GRANT / REVOKE ... ON [TABLE] t1 [, ...] TO/FROM role
            if ($tok === 'grant' || $tok === 'revoke') {
                [$next, $ddlUnverifiable] = $this->parseGrantRevoke($tokens, $i, $addTable, $alterDefaultPrivileges);
                if ($ddlUnverifiable) {
                    $unverifiable = true;
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 7. DDL: REFRESH MATERIALIZED VIEW [CONCURRENTLY] view
            if ($tok === 'refresh' && ($tokens[$i + 1] ?? null) === 'materialized' && ($tokens[$i + 2] ?? null) === 'view') {
                $pos = $i + 3;
                if (($tokens[$pos] ?? null) === 'concurrently') {
                    $pos++;
                }
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    $unverifiable = true;
                } else {
                    $addTable($ref['schema'], $ref['table'], 'DDL');
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 8. DDL: ATTACH / DETACH PARTITION (if encountered standalone or inside multi-action ALTER TABLE)
            if (($tok === 'attach' || $tok === 'detach') && ($tokens[$i + 1] ?? null) === 'partition') {
                [$ref, $next, $bad] = $this->readTableReference($tokens, $i + 2, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    $unverifiable = true;
                } else {
                    $addTable($ref['schema'], $ref['table'], 'DDL');
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 9. WRITE: DELETE FROM [ONLY] table [USING t1, ...]
            if ($tok === 'delete' && ($tokens[$i + 1] ?? null) === 'from') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if (! in_array($prev, ['for', 'on', 'before', 'after', 'or'], true)) {
                    $pos = $i + 2;
                    if (($tokens[$pos] ?? null) === 'only') {
                        $pos++;
                    }
                    [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
                    if ($bad || $ref === null) {
                        $unverifiable = true;
                    } else {
                        $addTable($ref['schema'], $ref['table'], 'WRITE');
                    }
                    $i = max($i + 1, $next);

                    continue;
                }
            }

            // 10. WRITE: UPDATE [ONLY] table
            if ($tok === 'update') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if (in_array($prev, ['do', 'then', 'for', 'on', 'before', 'after', 'or', 'of', 'no', 'key'], true)) {
                    $i++;

                    continue;
                }
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    $unverifiable = true;
                } else {
                    $addTable($ref['schema'], $ref['table'], 'WRITE');
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 11. WRITE: INSERT INTO table
            if ($tok === 'insert' && ($tokens[$i + 1] ?? null) === 'into') {
                [$ref, $next, $bad] = $this->readTableReference($tokens, $i + 2, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    $unverifiable = true;
                } else {
                    $addTable($ref['schema'], $ref['table'], 'WRITE');
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 12. WRITE: MERGE INTO [ONLY] table ... USING source
            if ($tok === 'merge' && ($tokens[$i + 1] ?? null) === 'into') {
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    $unverifiable = true;
                } else {
                    $addTable($ref['schema'], $ref['table'], 'WRITE');
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 13. COPY [ONLY] table (cols) FROM / TO ...
            if ($tok === 'copy' && ($i === 0 || ($tokens[$i - 1] ?? null) === ';')) {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === '(') {
                    $i++;

                    continue;
                }
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    $unverifiable = true;
                    $i++;

                    continue;
                }
                $scan = $next;
                if (($tokens[$scan] ?? null) === '(') {
                    $scan = $this->skipBalancedParens($tokens, $scan);
                }
                $direction = $tokens[$scan] ?? null;
                $addTable($ref['schema'], $ref['table'], $direction === 'to' ? 'READ' : 'WRITE');
                // Advance past FROM/TO target so COPY ... FROM stdin is not treated as SELECT FROM
                $i = $direction === 'from' || $direction === 'to' ? $scan + 2 : $next;

                continue;
            }

            // 14. LOCK [TABLE] [ONLY] t1 [, t2 ...]
            if ($tok === 'lock' && ($i === 0 || ($tokens[$i - 1] ?? null) === ';')) {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'table') {
                    $pos++;
                }
                [$pos, $foundAny, $bad] = $this->readTableList($tokens, $pos, 'WRITE', $addTable);
                if ($bad || ! $foundAny) {
                    $unverifiable = true;
                }
                $i = max($i + 1, $pos);

                continue;
            }

            // 15. TABLE [ONLY] relation (PG shorthand for SELECT * FROM relation)
            if ($tok === 'table' && ($i === 0 || in_array($tokens[$i - 1] ?? null, [';', '(', 'union', 'intersect', 'except', 'all', 'distinct'], true))) {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    $unverifiable = true;
                } elseif (! $this->isFilteredCte($scopeStack, $ref['schema'], $ref['table'])) {
                    $addTable($ref['schema'], $ref['table'], 'READ');
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 16. USING in DELETE ... USING t1, t2 and MERGE ... USING source (ignore JOIN ... USING (col) & CREATE POLICY ... USING (...))
            if ($tok === 'using') {
                $nextTok = $tokens[$i + 1] ?? null;
                if ($nextTok !== '(' && $nextTok !== null && ! in_array($tokens[$i - 1] ?? null, ['index', 'gist', 'gin', 'btree', 'hash', 'spgist', 'brin'], true)) {
                    // Check if previous tokens indicate CREATE INDEX ... USING method
                    if ($this->isIndexMethodUsing($tokens, $i)) {
                        $i++;

                        continue;
                    }
                    $setInFrom(true);
                    $i = max($i + 1, $parseFromItem($i + 1));

                    continue;
                }
                $i++;

                continue;
            }

            // 17. REFERENCES <table> (foreign key reference in DDL)
            if ($tok === 'references') {
                [$ref, $next, $bad] = $this->readTableReference($tokens, $i + 1, rejectFunctionCalls: false);
                if ($bad) {
                    $unverifiable = true;
                } elseif ($ref !== null) {
                    $addTable($ref['schema'], $ref['table'], 'READ');
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 18. READ: FROM / JOIN / comma in active FROM list (with false-FROM suppression & parenthesized joins)
            if ($tok === ',' && $isInFrom()) {
                $i = max($i + 1, $parseFromItem($i + 1));

                continue;
            }

            if (
                $isInFrom()
                && (
                    isset(self::FROM_END_KEYWORDS[$tok])
                    || ($tok === 'on' && ($tokens[$i + 1] ?? null) === 'conflict')
                    || ($tok === 'when' && (($tokens[$i + 1] ?? null) === 'matched' || (($tokens[$i + 1] ?? null) === 'not' && ($tokens[$i + 2] ?? null) === 'matched')))
                )
            ) {
                $setInFrom(false);
                $i++;

                continue;
            }

            if ($tok === 'from' || $tok === 'join') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                $topParen = $parenStack === [] ? null : $parenStack[array_key_last($parenStack)];
                $insideFunctionFrom = $topParen !== null && ($topParen['isFromFunction'] ?? false) === true;

                if (
                    $tok === 'from'
                    && (
                        $prev === 'distinct'
                        || $prev === 'rows'
                        || ($prev === 'values' && ($tokens[$i - 2] ?? null) === 'for')
                        || $insideFunctionFrom
                    )
                ) {
                    $i++;

                    continue;
                }
                // Suppress FETCH ... FROM cursor / MOVE ... FROM cursor
                if ($tok === 'from' && $this->isCursorFetchFrom($tokens, $i)) {
                    $i++;

                    continue;
                }

                $setInFrom(true);
                $i = max($i + 1, $parseFromItem($i + 1));

                continue;
            }

            $i++;
        }

        if ($parenStack !== []) {
            $unverifiable = true;
        }

        return [
            'tables' => array_values($tables),
            'cte_names' => array_keys($cteNames),
            'dynamic_sql_unverifiable' => $unverifiable,
        ];
    }

    /**
     * @return array{tokens: list<string>, unverifiable: bool}
     */
    private function tokenize(string $sql): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($sql);

        while ($offset < $length) {
            if (preg_match(self::TOKEN_PATTERN, $sql, $match, offset: $offset) !== 1) {
                return ['tokens' => [], 'unverifiable' => true];
            }
            $token = $match[0];
            $offset += strlen($token);

            // Nested block comments /* ... /* ... */ ... */
            if ($token === '/*') {
                $depth = 1;
                while ($depth > 0 && preg_match('~/\*|\*/~', $sql, $comment, PREG_OFFSET_CAPTURE, $offset) === 1) {
                    [$delimiter, $position] = $comment[0];
                    $offset = $position + 2;
                    $depth += $delimiter === '/*' ? 1 : -1;
                }
                if ($depth > 0) {
                    return ['tokens' => [], 'unverifiable' => true];
                }

                continue;
            }

            // Whitespace and -- line comments
            if (trim($token) === '' || str_starts_with($token, '--')) {
                continue;
            }

            // Unterminated quotes
            if ($token === '"' || $token === "'") {
                return ['tokens' => [], 'unverifiable' => true];
            }

            // Dollar-quoted strings $$...$$ and $tag$...$tag$
            if ($token[0] === '$' && strlen($token) >= 2 && str_ends_with($token, '$')) {
                $end = strpos($sql, $token, $offset);
                if ($end === false) {
                    return ['tokens' => [], 'unverifiable' => true];
                }
                $offset = $end + strlen($token);
                $tokens[] = "''";

                continue;
            }

            // Unicode escaped strings/identifiers (reject U&"..." fail-closed)
            if (strlen($token) >= 3 && ($token[0] === 'u' || $token[0] === 'U') && $token[1] === '&') {
                if ($token[2] === '"') {
                    return ['tokens' => [], 'unverifiable' => true];
                }
                $tokens[] = "''";

                continue;
            }

            // Single-quoted and E'...' string literals
            if ($token[0] === "'" || (strlen($token) > 1 && $token[1] === "'" && ($token[0] === 'e' || $token[0] === 'E'))) {
                $tokens[] = "''";

                continue;
            }

            $tokens[] = $token[0] === '"' ? $token : strtolower($token);
        }

        return ['tokens' => $tokens, 'unverifiable' => false];
    }

    /**
     * @param  list<string>  $tokens
     * @param  callable(?string, string, string): void  $addTable
     * @return array{0: int, 1: bool}
     */
    private function parseCreate(array $tokens, int $start, callable $addTable): array
    {
        $pos = $start + 1;
        $count = count($tokens);

        // Skip modifiers: OR REPLACE, TEMP/TEMPORARY, UNLOGGED, FOREIGN, UNIQUE, RECURSIVE, MATERIALIZED
        while ($pos < $count) {
            $t = $tokens[$pos];
            if ($t === 'or' && ($tokens[$pos + 1] ?? null) === 'replace') {
                $pos += 2;

                continue;
            }
            if (in_array($t, ['temp', 'temporary', 'unlogged', 'foreign', 'unique', 'recursive', 'materialized', 'constraint'], true)) {
                $pos++;

                continue;
            }
            break;
        }

        $object = $tokens[$pos] ?? null;

        if ($object === 'table' || $object === 'view') {
            $pos++;
            if (($tokens[$pos] ?? null) === 'if' && ($tokens[$pos + 1] ?? null) === 'not' && ($tokens[$pos + 2] ?? null) === 'exists') {
                $pos += 3;
            }
            [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
            if ($bad || $ref === null) {
                return [$pos, true];
            }
            $addTable($ref['schema'], $ref['table'], 'DDL');

            // Check PARTITION OF <parent>
            if (($tokens[$next] ?? null) === 'partition' && ($tokens[$next + 1] ?? null) === 'of') {
                [$parentRef, $parentNext, $parentBad] = $this->readTableReference($tokens, $next + 2, rejectFunctionCalls: false);
                if ($parentBad || $parentRef === null) {
                    return [$next + 2, true];
                }
                $addTable($parentRef['schema'], $parentRef['table'], 'DDL');

                return [$parentNext, false];
            }

            return [$next, false];
        }

        if ($object === 'index') {
            $pos++;
            if (($tokens[$pos] ?? null) === 'concurrently') {
                $pos++;
            }
            if (($tokens[$pos] ?? null) === 'if' && ($tokens[$pos + 1] ?? null) === 'not' && ($tokens[$pos + 2] ?? null) === 'exists') {
                $pos += 3;
            }
            // Optional index name before ON
            if (($tokens[$pos] ?? null) !== 'on') {
                $pos++;
            }
            if (($tokens[$pos] ?? null) === 'on') {
                $pos++;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    return [$pos, true];
                }
                $addTable($ref['schema'], $ref['table'], 'DDL');

                return [$next, false];
            }

            return [$pos, false];
        }

        if ($object === 'policy') {
            $pos++;
            // Skip policy name
            if (isset($tokens[$pos])) {
                $pos++;
            }
            if (($tokens[$pos] ?? null) === 'on') {
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos + 1, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    return [$pos + 1, true];
                }
                $addTable($ref['schema'], $ref['table'], 'DDL');

                return [$next, false];
            }

            return [$pos, true];
        }

        if ($object === 'trigger') {
            // Advance until ON <table> (before FOR EACH / EXECUTE)
            $scan = $pos + 1;
            while ($scan < $count && $tokens[$scan] !== ';') {
                if ($tokens[$scan] === 'on') {
                    [$ref, $next, $bad] = $this->readTableReference($tokens, $scan + 1, rejectFunctionCalls: false);
                    if ($bad || $ref === null) {
                        return [$scan + 1, true];
                    }
                    $addTable($ref['schema'], $ref['table'], 'DDL');

                    return [$next, false];
                }
                $scan++;
            }

            return [$pos, false];
        }

        return [$start + 1, false];
    }

    /**
     * @param  list<string>  $tokens
     * @param  callable(?string, string, string): void  $addTable
     * @return array{0: int, 1: bool}
     */
    private function parseAlter(array $tokens, int $start, callable $addTable): array
    {
        $pos = $start + 1;
        if (in_array($tokens[$pos] ?? null, ['foreign', 'materialized'], true)) {
            $pos++;
        }
        $object = $tokens[$pos] ?? null;

        if ($object === 'table' || $object === 'view') {
            $pos++;
            if (($tokens[$pos] ?? null) === 'if' && ($tokens[$pos + 1] ?? null) === 'exists') {
                $pos += 2;
            }
            if (($tokens[$pos] ?? null) === 'only') {
                $pos++;
            }
            [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
            if ($bad || $ref === null) {
                return [$pos, true];
            }
            $addTable($ref['schema'], $ref['table'], 'DDL');

            return [$next, false];
        }

        if ($object === 'policy') {
            $pos += 2; // skip policy name
            if (($tokens[$pos] ?? null) === 'on') {
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos + 1, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    return [$pos + 1, true];
                }
                $addTable($ref['schema'], $ref['table'], 'DDL');

                return [$next, false];
            }

            return [$pos, true];
        }

        return [$start + 1, false];
    }

    /**
     * @param  list<string>  $tokens
     * @param  callable(?string, string, string): void  $addTable
     * @return array{0: int, 1: bool}
     */
    private function parseDrop(array $tokens, int $start, callable $addTable): array
    {
        $pos = $start + 1;
        if (in_array($tokens[$pos] ?? null, ['foreign', 'materialized'], true)) {
            $pos++;
        }
        $object = $tokens[$pos] ?? null;

        if ($object === 'table' || $object === 'view') {
            $pos++;
            if (($tokens[$pos] ?? null) === 'if' && ($tokens[$pos + 1] ?? null) === 'exists') {
                $pos += 2;
            }
            [$next, $foundAny, $bad] = $this->readTableList($tokens, $pos, 'DDL', $addTable);

            return [$next, $bad || ! $foundAny];
        }

        if ($object === 'policy' || $object === 'trigger') {
            $pos++;
            if (($tokens[$pos] ?? null) === 'if' && ($tokens[$pos + 1] ?? null) === 'exists') {
                $pos += 2;
            }
            $pos++; // skip policy/trigger name
            if (($tokens[$pos] ?? null) === 'on') {
                [$ref, $next, $bad] = $this->readTableReference($tokens, $pos + 1, rejectFunctionCalls: false);
                if ($bad || $ref === null) {
                    return [$pos + 1, true];
                }
                $addTable($ref['schema'], $ref['table'], 'DDL');

                return [$next, false];
            }

            return [$pos, true];
        }

        return [$start + 1, false];
    }

    /**
     * @param  list<string>  $tokens
     * @param  callable(?string, string, string): void  $addTable
     * @return array{0: int, 1: bool}
     */
    private function parseGrantRevoke(array $tokens, int $start, callable $addTable, bool $alterDefaultPrivileges): array
    {
        $count = count($tokens);
        $scan = $start + 1;

        while ($scan < $count && $tokens[$scan] !== ';') {
            if ($tokens[$scan] === 'on') {
                $pos = $scan + 1;
                $nextTok = $tokens[$pos] ?? null;
                if ($nextTok === null) {
                    return [$pos, true];
                }
                $roleSeparator = $tokens[$start] === 'grant' ? 'to' : 'from';
                $defaultTablePrivileges = $alterDefaultPrivileges && $nextTok === 'tables'
                    && ($tokens[$pos + 1] ?? null) === $roleSeparator;
                if ($defaultTablePrivileges || isset(self::NON_TABLE_GRANT_OBJECTS[$nextTok])) {
                    // Advance to end of GRANT/REVOKE statement so REVOKE ... FROM role is not read as SELECT FROM
                    while ($pos < $count && $tokens[$pos] !== ';') {
                        $pos++;
                    }

                    return [$pos, false];
                }
                if ($nextTok === 'table') {
                    $pos++;
                }
                [$next, $foundAny, $bad] = $this->readTableList($tokens, $pos, 'DDL', $addTable);
                // Advance to end of GRANT/REVOKE statement so REVOKE ... FROM <role> is skipped
                $end = $next;
                while ($end < $count && $tokens[$end] !== ';') {
                    $end++;
                }

                return [$end, $bad || ! $foundAny];
            }
            $scan++;
        }

        // Role membership GRANT role1 TO role2 / REVOKE role1 FROM role2 (no ON clause)
        return [$scan, false];
    }

    /**
     * Reads a comma-separated list of table references.
     *
     * @param  list<string>  $tokens
     * @param  callable(?string, string, string): void  $addTable
     * @return array{0: int, 1: bool, 2: bool} [nextPos, foundAny, unverifiable]
     */
    private function readTableList(array $tokens, int $pos, string $access, callable $addTable): array
    {
        $count = count($tokens);
        $foundAny = false;

        while ($pos < $count) {
            if (($tokens[$pos] ?? null) === 'only') {
                $pos++;
            }
            [$ref, $next, $bad] = $this->readTableReference($tokens, $pos, rejectFunctionCalls: false);
            if ($bad) {
                return [$next, $foundAny, true];
            }
            if ($ref === null) {
                break;
            }
            $foundAny = true;
            $addTable($ref['schema'], $ref['table'], $access);
            $pos = $next;
            if (($tokens[$pos] ?? null) === '*') {
                $pos++;
            }
            if (($tokens[$pos] ?? null) !== ',') {
                break;
            }
            $pos++;
        }

        return [$pos, $foundAny, false];
    }

    /**
     * Parses `<cte_name> [(col_list)] AS [NOT] [MATERIALIZED] (` starting at $pos.
     *
     * @param  list<string>  $tokens
     * @return ?array{0: string, 1: int}
     */
    private function parseCteHeader(array $tokens, int $pos): ?array
    {
        if (! isset($tokens[$pos]) || ! $this->isIdentifierToken($tokens[$pos])) {
            return null;
        }

        $cteName = $this->unquoteIdentifier($tokens[$pos]);
        $look = $pos + 1;
        if (($tokens[$look] ?? null) === '(') {
            $look = $this->skipBalancedParens($tokens, $look);
        }
        if (($tokens[$look] ?? null) !== 'as') {
            return null;
        }
        $look++;
        if (($tokens[$look] ?? null) === 'not') {
            $look++;
        }
        if (($tokens[$look] ?? null) === 'materialized') {
            $look++;
        }
        if (($tokens[$look] ?? null) !== '(') {
            return null;
        }

        return [$cteName, $look];
    }

    /**
     * @param  list<array{depth: int, ctes: array<string, true>}>  $scopeStack
     */
    private function addCteToScope(array &$scopeStack, int $depth, string $cteName): void
    {
        for ($idx = count($scopeStack) - 1; $idx >= 0; $idx--) {
            if ($scopeStack[$idx]['depth'] === $depth) {
                $scopeStack[$idx]['ctes'][$cteName] = true;

                return;
            }
        }
    }

    /**
     * @param  list<array{depth: int, ctes: array<string, true>}>  $scopeStack
     */
    private function isFilteredCte(array $scopeStack, ?string $schema, string $table): bool
    {
        if ($schema !== null) {
            return false;
        }
        foreach ($scopeStack as $scope) {
            if (isset($scope['ctes'][$table])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     * @return array{0: ?array{schema: ?string, table: string}, 1: int, 2: bool} [ref, nextPos, unverifiable]
     */
    private function readTableReference(array $tokens, int $pos, bool $rejectFunctionCalls): array
    {
        $tok = $tokens[$pos] ?? null;
        if ($tok === null) {
            return [null, $pos, true];
        }

        // Dynamic placeholders in relation position -> fail closed
        if ($this->isDynamicPlaceholder($tok)) {
            return [null, $pos + 1, true];
        }

        if ($tok === '(' || ! $this->isIdentifierToken($tok) || isset(self::RESERVED_NON_TABLE_KEYWORDS[$tok])) {
            return [null, $pos, false];
        }

        $first = $this->unquoteIdentifier($tok);
        $pos++;

        if (($tokens[$pos] ?? null) === '.') {
            $nextTok = $tokens[$pos + 1] ?? null;
            if ($nextTok === null || $this->isDynamicPlaceholder($nextTok) || ! $this->isIdentifierToken($nextTok)) {
                return [null, $pos + 1, true];
            }
            $second = $this->unquoteIdentifier($nextTok);
            $pos += 2;
            if ($rejectFunctionCalls && ($tokens[$pos] ?? null) === '(') {
                return [null, $pos, false];
            }

            return [['schema' => $first, 'table' => $second], $pos, false];
        }

        if ($rejectFunctionCalls && ($tokens[$pos] ?? null) === '(') {
            return [null, $pos, false];
        }

        return [['schema' => null, 'table' => $first], $pos, false];
    }

    private function isDynamicPlaceholder(string $token): bool
    {
        if ($token === '?' || $token === '%' || $token === '{' || $token === '}' || $token === '$') {
            return true;
        }
        if (str_starts_with($token, '$') || str_starts_with($token, ':')) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function isInRelationPosition(array $tokens, int $pos): bool
    {
        $prev = $pos > 0 ? $tokens[$pos - 1] : null;

        return in_array($prev, ['from', 'join', 'into', 'update', 'table', 'truncate'], true);
    }

    /**
     * @param  list<string>  $tokens
     */
    private function isIndexMethodUsing(array $tokens, int $usingPos): bool
    {
        for ($k = $usingPos - 1; $k >= max(0, $usingPos - 12); $k--) {
            if ($tokens[$k] === ';') {
                return false;
            }
            if ($tokens[$k] === 'index') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function isCursorFetchFrom(array $tokens, int $fromPos): bool
    {
        for ($k = $fromPos - 1; $k >= max(0, $fromPos - 6); $k--) {
            $t = $tokens[$k];
            if ($t === ';' || $t === 'select' || $t === 'delete' || $t === 'update') {
                return false;
            }
            if ($t === 'fetch' || $t === 'move') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function skipFromItemSuffix(array $tokens, int $pos): int
    {
        if (($tokens[$pos] ?? null) === 'with' && ($tokens[$pos + 1] ?? null) === 'ordinality') {
            $pos += 2;
        }
        if (($tokens[$pos] ?? null) === 'tablesample' && isset($tokens[$pos + 1])) {
            $pos += 2;
            if (($tokens[$pos] ?? null) === '(') {
                $pos = $this->skipBalancedParens($tokens, $pos);
            }
            if (($tokens[$pos] ?? null) === 'repeatable' && ($tokens[$pos + 1] ?? null) === '(') {
                $pos = $this->skipBalancedParens($tokens, $pos + 1);
            }
        }
        $afterAlias = $this->skipTableAlias($tokens, $pos);
        if ($afterAlias > $pos && ($tokens[$afterAlias] ?? null) === '(') {
            return $this->skipBalancedParens($tokens, $afterAlias);
        }

        return $afterAlias;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function skipTableAlias(array $tokens, int $pos): int
    {
        if (($tokens[$pos] ?? null) === 'as' && isset($tokens[$pos + 1])) {
            return $pos + 2;
        }
        if (isset($tokens[$pos]) && ! isset(self::CLAUSE_STOP_KEYWORDS[$tokens[$pos]]) && $this->isIdentifierToken($tokens[$pos])) {
            return $pos + 1;
        }

        return $pos;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function skipBalancedParens(array $tokens, int $openIndex): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($k = $openIndex; $k < $count; $k++) {
            if ($tokens[$k] === '(') {
                $depth++;
            } elseif ($tokens[$k] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $k + 1;
                }
            }
        }

        return $count;
    }

    private function isIdentifierToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if ($token[0] === '"' && strlen($token) >= 2 && str_ends_with($token, '"')) {
            return true;
        }

        return preg_match('/\A[a-z_][a-z0-9_$]*\z/', $token) === 1;
    }

    private function unquoteIdentifier(string $identifier): string
    {
        return ($identifier !== '' && $identifier[0] === '"')
            ? str_replace('""', '"', substr($identifier, 1, -1))
            : $identifier;
    }
}
