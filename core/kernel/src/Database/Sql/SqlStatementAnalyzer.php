<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database\Sql;

use FlexCMS\Kernel\Database\DirectStateMutationException;

final class SqlStatementAnalyzer
{
    private const string TOKEN_PATTERN = <<<'REGEX'
        ~\G(?:\s+|--[^\r\n]*|/\*|[Uu]&"(?:""|[^"]++)*+"|[Uu]&'(?:''|[^\']++)*+'|[Ee]'(?:\\.|''|[^'\\]++)*+'|'(?:''|[^\']++)*+'|"(?:""|[^"]++)*+"|\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\$|[a-zA-Z_\x80-\xff][a-zA-Z_0-9$\x80-\xff]*|.)~s
        REGEX;

    public static function analyze(string $sql): SqlStatementAnalysis
    {
        $tokens = self::tokenize($sql);
        $count = count($tokens);
        $cteNames = [];
        $tableRefs = [];
        $mutations = [];

        /** @var list<array{isFromFunction: bool, inWithList: bool, isRecursive: bool, cteScopeDepth: int, pendingCte: ?string}> $parenStack */
        $parenStack = [];
        /** @var list<array{depth: int, ctes: array<string, true>}> $scopeStack */
        $scopeStack = [['depth' => 0, 'ctes' => []]];
        /** @var array<int, SqlTableReference> $insertTargets */
        $insertTargets = [];
        /** @var array<int, SqlTableReference> $mergeTargets */
        $mergeTargets = [];

        $i = 0;
        while ($i < $count) {
            $tok = $tokens[$i];

            if ($tok === ';') {
                if ($parenStack === []) {
                    $scopeStack = [['depth' => 0, 'ctes' => []]];
                    $insertTargets = [];
                    $mergeTargets = [];
                }
                $i++;

                continue;
            }

            if ($tok === '(') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                $parenStack[] = [
                    'isFromFunction' => in_array($prev, ['extract', 'trim', 'substring', 'overlay', 'position'], true),
                    'inWithList' => false,
                    'isRecursive' => false,
                    'cteScopeDepth' => 0,
                    'pendingCte' => null,
                ];
                $i++;

                continue;
            }

            if ($tok === ')') {
                if ($parenStack !== []) {
                    $popped = array_pop($parenStack);
                    $newDepth = count($parenStack);

                    while (count($scopeStack) > 1 && $scopeStack[array_key_last($scopeStack)]['depth'] > $newDepth) {
                        array_pop($scopeStack);
                    }
                    unset($insertTargets[$newDepth + 1], $mergeTargets[$newDepth + 1]);

                    if ($popped['inWithList']) {
                        if ($popped['pendingCte'] !== null) {
                            self::addCteToScope($scopeStack, $popped['cteScopeDepth'], $popped['pendingCte']);
                        }
                        if (($tokens[$i + 1] ?? null) === ',') {
                            $parsed = self::parseCteHeader($tokens, $i + 2);
                            if ($parsed !== null) {
                                [$cteName, $bodyOpenParen] = $parsed;
                                $cteNames[$cteName] = true;
                                if ($popped['isRecursive']) {
                                    self::addCteToScope($scopeStack, $popped['cteScopeDepth'], $cteName);
                                    $pendingCte = null;
                                } else {
                                    $pendingCte = $cteName;
                                }
                                $parenStack[] = [
                                    'isFromFunction' => false,
                                    'inWithList' => true,
                                    'isRecursive' => $popped['isRecursive'],
                                    'cteScopeDepth' => $popped['cteScopeDepth'],
                                    'pendingCte' => $pendingCte,
                                ];
                                $i = $bodyOpenParen + 1;

                                continue;
                            }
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
                $parsed = self::parseCteHeader($tokens, $pos);
                if ($parsed !== null) {
                    [$cteName, $bodyOpenParen] = $parsed;
                    $lastScopeKey = array_key_last($scopeStack);
                    if ($lastScopeKey !== null && $scopeStack[$lastScopeKey]['depth'] < $depth) {
                        $scopeStack[] = ['depth' => $depth, 'ctes' => []];
                    }
                    $cteNames[$cteName] = true;
                    if ($isRecursive) {
                        self::addCteToScope($scopeStack, $depth, $cteName);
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
                    ];
                    $i = $bodyOpenParen + 1;

                    continue;
                }
                $i++;

                continue;
            }

            // 2. FROM / JOIN (ignore IS [NOT] DISTINCT FROM, ROWS FROM(...), and EXTRACT/TRIM/SUBSTRING/OVERLAY/POSITION(... FROM ...))
            if ($tok === 'from' || $tok === 'join') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                $topParen = $parenStack === [] ? null : $parenStack[array_key_last($parenStack)];
                $insideFunctionFrom = $topParen !== null && $topParen['isFromFunction'];
                if ($tok === 'from' && ($prev === 'distinct' || $prev === 'rows' || $insideFunctionFrom)) {
                    $i++;

                    continue;
                }

                if ($tok === 'join') {
                    $pos = $i + 1;
                    if (($tokens[$pos] ?? null) === 'only') {
                        $pos++;
                    }
                    if (($tokens[$pos] ?? null) === 'lateral') {
                        $pos++;
                    }
                    [$ref] = self::readTableReference($tokens, $pos, 'join');
                    if ($ref !== null && ! self::isFilteredCte($scopeStack, $ref)) {
                        $tableRefs[] = $ref;
                    }
                    $i++;

                    continue;
                }

                $scan = $i + 1;
                while ($scan < $count) {
                    if (($tokens[$scan] ?? null) === 'only') {
                        $scan++;
                    }
                    if (($tokens[$scan] ?? null) === 'lateral') {
                        $scan++;
                    }

                    if (
                        ($tokens[$scan] ?? null) === 'rows'
                        && ($tokens[$scan + 1] ?? null) === 'from'
                        && ($tokens[$scan + 2] ?? null) === '('
                    ) {
                        $scan = self::skipBalancedParens($tokens, $scan + 2);
                        $scan = self::skipFromItemSuffix($tokens, $scan);
                    } elseif (($tokens[$scan] ?? null) === '(') {
                        $scan = self::skipBalancedParens($tokens, $scan);
                        $scan = self::skipFromItemSuffix($tokens, $scan);
                    } else {
                        [$ref, $next] = self::readTableReference($tokens, $scan, 'from');
                        if ($ref !== null) {
                            if (! self::isFilteredCte($scopeStack, $ref)) {
                                $tableRefs[] = $ref;
                            }
                            $scan = self::skipFromItemSuffix($tokens, $next);
                        } elseif (($tokens[$next] ?? null) === '(') {
                            $scan = self::skipBalancedParens($tokens, $next);
                            $scan = self::skipFromItemSuffix($tokens, $scan);
                        } else {
                            break;
                        }
                    }

                    if (($tokens[$scan] ?? null) !== ',') {
                        break;
                    }
                    $scan++;
                }
                $i++;

                continue;
            }

            // 3. DELETE FROM [ONLY] <table>
            if ($tok === 'delete' && ($tokens[$i + 1] ?? null) === 'from') {
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref, $next] = self::readTableReference($tokens, $pos, 'delete');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                }
                $i = max($i + 1, $next);

                continue;
            }

            // 4. UPDATE [ONLY] <table> [[AS] alias] SET ...
            if ($tok === 'update') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if ($prev === 'do' || $prev === 'then' || $prev === 'for') {
                    $i++;

                    continue;
                }
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref, $pos] = self::readTableReference($tokens, $pos, 'update');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    if (($tokens[$pos] ?? null) === '*') {
                        $pos++;
                    }
                    $pos = self::skipTableAlias($tokens, $pos, stopOn: ['set']);
                    if (($tokens[$pos] ?? null) === 'set') {
                        [$cols] = self::parseSetAssignments($tokens, $pos + 1);
                        if ($cols !== []) {
                            $mutations[] = new SqlColumnMutation($ref->schema, $ref->table, $cols);
                        }
                        $i = $pos + 1;

                        continue;
                    }
                }
                $i++;

                continue;
            }

            // 5. INSERT INTO <table> ... [ON CONFLICT ... DO UPDATE SET ...]
            if ($tok === 'insert' && ($tokens[$i + 1] ?? null) === 'into') {
                $depth = count($parenStack);
                [$ref] = self::readTableReference($tokens, $i + 2, 'into');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    $insertTargets[$depth] = $ref;
                }
                $i++;

                continue;
            }

            if ($tok === 'do' && ($tokens[$i + 1] ?? null) === 'update' && ($tokens[$i + 2] ?? null) === 'set') {
                $depth = count($parenStack);
                $target = $insertTargets[$depth] ?? null;
                if ($target !== null) {
                    [$cols] = self::parseSetAssignments($tokens, $i + 3);
                    if ($cols !== []) {
                        $mutations[] = new SqlColumnMutation($target->schema, $target->table, $cols);
                    }
                }
                $i += 3;

                continue;
            }

            // 6. MERGE INTO [ONLY] <table> ... WHEN ... THEN UPDATE SET ...
            if ($tok === 'merge' && ($tokens[$i + 1] ?? null) === 'into') {
                $depth = count($parenStack);
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    $pos++;
                }
                [$ref] = self::readTableReference($tokens, $pos, 'merge');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    $mergeTargets[$depth] = $ref;
                }
                $i++;

                continue;
            }

            if ($tok === 'then' && ($tokens[$i + 1] ?? null) === 'update' && ($tokens[$i + 2] ?? null) === 'set') {
                $depth = count($parenStack);
                $target = $mergeTargets[$depth] ?? null;
                if ($target !== null) {
                    [$cols] = self::parseSetAssignments($tokens, $i + 3);
                    if ($cols !== []) {
                        $mutations[] = new SqlColumnMutation($target->schema, $target->table, $cols);
                    }
                }
                $i += 3;

                continue;
            }

            // 7. TRUNCATE [TABLE] [ONLY] <table> [, ...] / LOCK [TABLE] [ONLY] <table> [, ...] / COPY <table>
            if (
                ($tok === 'truncate' || $tok === 'lock' || $tok === 'copy')
                && ($i === 0 || ($tokens[$i - 1] ?? null) === ';')
            ) {
                $pos = $i + 1;
                if ($tok !== 'copy') {
                    if (($tokens[$pos] ?? null) === 'table') {
                        $pos++;
                    }
                    while ($pos < $count) {
                        if (($tokens[$pos] ?? null) === 'only') {
                            $pos++;
                        }
                        [$ref, $next] = self::readTableReference($tokens, $pos, $tok);
                        if ($ref === null) {
                            break;
                        }
                        $tableRefs[] = $ref;
                        $pos = $next;
                        if (($tokens[$pos] ?? null) === '*') {
                            $pos++;
                        }
                        if (($tokens[$pos] ?? null) !== ',') {
                            break;
                        }
                        $pos++;
                    }
                } else {
                    if (($tokens[$pos] ?? null) === 'only') {
                        $pos++;
                    }
                    [$ref] = self::readTableReference($tokens, $pos, $tok);
                    if ($ref !== null) {
                        $tableRefs[] = $ref;
                    }
                }
                $i++;

                continue;
            }

            $i++;
        }

        return new SqlStatementAnalysis(array_keys($cteNames), $tableRefs, $mutations);
    }

    /** @return list<string> */
    public static function tokenize(string $sql): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($sql);

        while ($offset < $length) {
            if (preg_match(self::TOKEN_PATTERN, $sql, $match, offset: $offset) !== 1) {
                throw new DirectStateMutationException('Cannot tokenize SQL statement.');
            }
            $token = $match[0];
            $offset += strlen($token);

            if ($token === '/*') {
                $depth = 1;
                while ($depth > 0 && preg_match('~/\*|\*/~', $sql, $comment, PREG_OFFSET_CAPTURE, $offset) === 1) {
                    [$delimiter, $position] = $comment[0];
                    $offset = $position + 2;
                    $depth += $delimiter === '/*' ? 1 : -1;
                }
                if ($depth > 0) {
                    throw new DirectStateMutationException('Unterminated SQL block comment rejected.');
                }

                continue;
            }
            if (trim($token) === '' || str_starts_with($token, '--')) {
                continue;
            }
            if ($token === '"' || $token === "'") {
                throw new DirectStateMutationException('Unterminated SQL quoted literal or identifier rejected.');
            }
            if ($token[0] === '$' && strlen($token) >= 2) {
                $end = strpos($sql, $token, $offset);
                if ($end === false) {
                    throw new DirectStateMutationException('Unterminated dollar-quoted string rejected.');
                }
                $offset = $end + strlen($token);
                $tokens[] = "''";

                continue;
            }
            if (strlen($token) >= 3 && ($token[0] === 'u' || $token[0] === 'U') && $token[1] === '&') {
                if ($token[2] === '"') {
                    throw new DirectStateMutationException('Unicode escaped SQL identifiers (U&"...") are forbidden.');
                }
                $tokens[] = "''";

                continue;
            }
            if ($token[0] === "'" || (strlen($token) > 1 && $token[1] === "'" && ($token[0] === 'e' || $token[0] === 'E'))) {
                $tokens[] = "''";

                continue;
            }

            $tokens[] = $token[0] === '"' ? $token : strtolower($token);
        }

        return $tokens;
    }

    /**
     * Parses `<cte_name> [(col_list)] AS [NOT] [MATERIALIZED] (` starting at $pos.
     *
     * @param  list<string>  $tokens
     * @return ?array{0: string, 1: int}
     */
    private static function parseCteHeader(array $tokens, int $pos): ?array
    {
        if (! isset($tokens[$pos]) || ! self::isIdentifierToken($tokens[$pos])) {
            return null;
        }

        $cteName = self::unquoteIdentifier($tokens[$pos]);
        $look = $pos + 1;
        if (($tokens[$look] ?? null) === '(') {
            $look = self::skipBalancedParens($tokens, $look);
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
    private static function addCteToScope(array &$scopeStack, int $depth, string $cteName): void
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
    private static function isFilteredCte(array $scopeStack, SqlTableReference $ref): bool
    {
        if ($ref->schema !== null) {
            return false;
        }
        foreach ($scopeStack as $scope) {
            if (isset($scope['ctes'][$ref->table])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     * @return array{0: ?SqlTableReference, 1: int}
     */
    private static function readTableReference(array $tokens, int $pos, string $clause): array
    {
        if (! isset($tokens[$pos]) || $tokens[$pos] === '(' || ! self::isIdentifierToken($tokens[$pos])) {
            return [null, $pos];
        }

        $rejectFunctionCalls = $clause === 'from' || $clause === 'join';
        $first = self::unquoteIdentifier($tokens[$pos]);
        $pos++;

        if (($tokens[$pos] ?? null) === '.' && isset($tokens[$pos + 1]) && self::isIdentifierToken($tokens[$pos + 1])) {
            $second = self::unquoteIdentifier($tokens[$pos + 1]);
            $pos += 2;
            if ($rejectFunctionCalls && ($tokens[$pos] ?? null) === '(') {
                return [null, $pos];
            }

            return [new SqlTableReference($first, $second, $clause), $pos];
        }

        if ($rejectFunctionCalls && ($tokens[$pos] ?? null) === '(') {
            return [null, $pos];
        }

        return [new SqlTableReference(null, $first, $clause), $pos];
    }

    /**
     * @param  list<string>  $tokens
     * @param  list<string>  $stopOn
     */
    private static function skipTableAlias(array $tokens, int $pos, array $stopOn = []): int
    {
        $clauseStops = [
            'where', 'join', 'inner', 'left', 'right', 'full', 'cross', 'natural',
            'on', 'using', 'group', 'order', 'having', 'limit', 'offset', 'fetch',
            'union', 'intersect', 'except', 'returning', 'set', 'values', 'into',
            'for', 'window', 'with', 'tablesample', ';', ')', ',',
            ...$stopOn,
        ];
        if (($tokens[$pos] ?? null) === 'as' && isset($tokens[$pos + 1])) {
            return $pos + 2;
        }
        if (isset($tokens[$pos]) && ! in_array($tokens[$pos], $clauseStops, true) && self::isIdentifierToken($tokens[$pos])) {
            return $pos + 1;
        }

        return $pos;
    }

    /** @param list<string> $tokens */
    private static function skipFromItemSuffix(array $tokens, int $pos): int
    {
        if (($tokens[$pos] ?? null) === 'with' && ($tokens[$pos + 1] ?? null) === 'ordinality') {
            $pos += 2;
        }
        if (($tokens[$pos] ?? null) === 'tablesample' && isset($tokens[$pos + 1])) {
            $pos += 2;
            if (($tokens[$pos] ?? null) === '(') {
                $pos = self::skipBalancedParens($tokens, $pos);
            }
            if (($tokens[$pos] ?? null) === 'repeatable' && ($tokens[$pos + 1] ?? null) === '(') {
                $pos = self::skipBalancedParens($tokens, $pos + 1);
            }
        }
        $afterAlias = self::skipTableAlias($tokens, $pos);
        if ($afterAlias > $pos && ($tokens[$afterAlias] ?? null) === '(') {
            return self::skipBalancedParens($tokens, $afterAlias);
        }

        return $afterAlias;
    }

    /** @param list<string> $tokens */
    private static function skipBalancedParens(array $tokens, int $openIndex): int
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

    /**
     * @param  list<string>  $tokens
     * @return array{0: list<string>, 1: int}
     */
    private static function parseSetAssignments(array $tokens, int $start): array
    {
        $columns = [];
        $count = count($tokens);
        $i = $start;
        $expectTarget = true;
        $depth = 0;
        $caseDepth = 0;

        while ($i < $count) {
            $tok = $tokens[$i];
            if ($depth === 0 && $caseDepth === 0) {
                if (in_array($tok, ['where', 'returning', 'when', ';', ')'], true)) {
                    break;
                }
                if ($tok === 'from' && ($i === 0 || ($tokens[$i - 1] ?? null) !== 'distinct')) {
                    break;
                }
            }
            if ($expectTarget && $depth === 0 && $caseDepth === 0) {
                if ($tok === '(') {
                    $j = $i + 1;
                    while ($j < $count && $tokens[$j] !== ')') {
                        if (self::isIdentifierToken($tokens[$j])) {
                            $columns[] = strtolower(self::unquoteIdentifier($tokens[$j]));
                        }
                        $j++;
                    }
                    $i = $j + 1;
                    if (($tokens[$i] ?? null) === '=') {
                        $i++;
                    }
                    $expectTarget = false;

                    continue;
                }
                if (self::isIdentifierToken($tok)) {
                    $col = strtolower(self::unquoteIdentifier($tok));
                    $j = $i + 1;
                    while ($j < $count && $tokens[$j] === '[') {
                        $bDepth = 1;
                        $j++;
                        while ($j < $count && $bDepth > 0) {
                            $bDepth += $tokens[$j] === '[' ? 1 : ($tokens[$j] === ']' ? -1 : 0);
                            $j++;
                        }
                    }
                    if (($tokens[$j] ?? null) === '=') {
                        $columns[] = $col;
                        $i = $j + 1;
                        $expectTarget = false;

                        continue;
                    }
                }
            }
            if ($tok === '(') {
                $depth++;
            } elseif ($tok === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($tok === 'case') {
                $caseDepth++;
            } elseif ($tok === 'end') {
                $caseDepth = max(0, $caseDepth - 1);
            } elseif ($tok === ',' && $depth === 0 && $caseDepth === 0) {
                $expectTarget = true;
            }
            $i++;
        }

        return [$columns, $i];
    }

    public static function isIdentifierToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if ($token[0] === '"' && strlen($token) >= 2) {
            return true;
        }

        return preg_match('/\A[a-z_][a-z0-9_$]*\z/', $token) === 1;
    }

    public static function unquoteIdentifier(string $identifier): string
    {
        return ($identifier !== '' && $identifier[0] === '"')
            ? str_replace('""', '"', substr($identifier, 1, -1))
            : $identifier;
    }
}
