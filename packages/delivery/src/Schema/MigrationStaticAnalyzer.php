<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use PhpToken;

/**
 * Token-based static analyzer for Laravel / Packman migration PHP files.
 * Uses PHP's native PhpToken::tokenize() and SqlTokenLexer (never regex-over-source parsing).
 */
final class MigrationStaticAnalyzer
{
    /** Allowed PostgreSQL index access methods in W1 transactional migrations. */
    private const array ALLOWED_INDEX_METHODS = ['btree', 'gin', 'gist'];

    /**
     * @return array{
     *     withinTransaction: bool,
     *     hasTablesFalse: bool,
     *     extendsClass: ?string,
     *     declaredConnection: ?string,
     *     createdTables: list<string>,
     *     alteredTables: list<string>,
     *     droppedTables: list<string>,
     *     issues: list<array{code: string, message: string, detail?: string}>,
     * }
     */
    public function analyzeFile(string $path): array
    {
        $source = file_get_contents($path);
        if ($source === false) {
            return [
                'withinTransaction' => true,
                'hasTablesFalse' => false,
                'extendsClass' => null,
                'declaredConnection' => null,
                'createdTables' => [],
                'alteredTables' => [],
                'droppedTables' => [],
                'issues' => [['code' => 'unreadable_migration', 'message' => "Cannot read migration file {$path}."]],
            ];
        }

        return $this->analyzeSource($source);
    }

    /**
     * @return array{
     *     withinTransaction: bool,
     *     hasTablesFalse: bool,
     *     extendsClass: ?string,
     *     declaredConnection: ?string,
     *     createdTables: list<string>,
     *     alteredTables: list<string>,
     *     droppedTables: list<string>,
     *     issues: list<array{code: string, message: string, detail?: string}>,
     * }
     */
    public function analyzeSource(string $source): array
    {
        $raw = PhpToken::tokenize($source);
        $tokens = [];
        foreach ($raw as $tok) {
            if ($tok->id === T_WHITESPACE || $tok->id === T_COMMENT || $tok->id === T_DOC_COMMENT) {
                continue;
            }
            $tokens[] = $tok;
        }

        $withinTransaction = true;
        $hasTablesFalse = false;
        $extendsClass = null;
        $declaredConnection = null;
        $createdTables = [];
        $alteredTables = [];
        $droppedTables = [];
        $issues = [];

        $count = count($tokens);

        // First scan class-level properties and helper methods (extends, withinTransaction, hasTables, getConnection).
        for ($i = 0; $i < $count; ++$i) {
            $tok = $tokens[$i];

            if ($tok->id === T_EXTENDS && $extendsClass === null && isset($tokens[$i + 1])) {
                $parts = explode('\\', $tokens[$i + 1]->text);
                $extendsClass = end($parts) ?: null;
            }

            if ($tok->id === T_VARIABLE && $tok->text === '$withinTransaction') {
                if (isset($tokens[$i + 1], $tokens[$i + 2]) && $tokens[$i + 1]->text === '=') {
                    if (strtolower($tokens[$i + 2]->text) === 'false') {
                        $withinTransaction = false;
                        $issues[] = [
                            'code' => 'non_transactional_migration',
                            'message' => 'Migration sets $withinTransaction = false, violating W1 transactional DDL boundary.',
                        ];
                    }
                }
            }

            if ($tok->id === T_FUNCTION && isset($tokens[$i + 1]) && $tokens[$i + 1]->id === T_STRING) {
                $fnName = $tokens[$i + 1]->text;
                $body = $this->extractBraceBlock($tokens, $i + 2);
                if ($fnName === 'hasTables' && $body !== null) {
                    $hasTablesFalse = $this->blockReturnsLiteral($body, 'false');
                } elseif ($fnName === 'getConnection' && $body !== null) {
                    $declaredConnection = $this->blockReturnsString($body);
                } elseif ($fnName === 'up' && $body !== null) {
                    $this->analyzeUpBody($body, $createdTables, $alteredTables, $droppedTables, $issues);
                }
            }
        }

        return [
            'withinTransaction' => $withinTransaction,
            'hasTablesFalse' => $hasTablesFalse,
            'extendsClass' => $extendsClass,
            'declaredConnection' => $declaredConnection,
            'createdTables' => array_values(array_unique($createdTables)),
            'alteredTables' => array_values(array_unique($alteredTables)),
            'droppedTables' => array_values(array_unique($droppedTables)),
            'issues' => $issues,
        ];
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return ?list<PhpToken>
     */
    private function extractBraceBlock(array $tokens, int $fromIndex): ?array
    {
        $count = count($tokens);
        $open = null;
        for ($i = $fromIndex; $i < $count; ++$i) {
            if ($tokens[$i]->text === '{') {
                $open = $i;
                break;
            }
            if ($tokens[$i]->text === ';') {
                return null;
            }
        }
        if ($open === null) {
            return null;
        }
        $depth = 0;
        $body = [];
        for ($i = $open; $i < $count; ++$i) {
            $text = $tokens[$i]->text;
            if ($text === '{') {
                ++$depth;
                if ($depth === 1) {
                    continue;
                }
            } elseif ($text === '}') {
                --$depth;
                if ($depth === 0) {
                    return $body;
                }
            }
            $body[] = $tokens[$i];
        }

        return null;
    }

    /** @param list<PhpToken> $body */
    private function blockReturnsLiteral(array $body, string $literal): bool
    {
        for ($i = 0, $n = count($body); $i < $n - 1; ++$i) {
            if ($body[$i]->id === T_RETURN && strtolower($body[$i + 1]->text) === $literal) {
                return true;
            }
        }

        return false;
    }

    /** @param list<PhpToken> $body */
    private function blockReturnsString(array $body): ?string
    {
        for ($i = 0, $n = count($body); $i < $n - 1; ++$i) {
            if ($body[$i]->id === T_RETURN && $body[$i + 1]->id === T_CONSTANT_ENCAPSED_STRING) {
                return $this->unquotePhpString($body[$i + 1]->text);
            }
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $body
     * @param  list<string>  $createdTables
     * @param  list<string>  $alteredTables
     * @param  list<string>  $droppedTables
     * @param  list<array{code: string, message: string, detail?: string}>  $issues
     */
    private function analyzeUpBody(
        array $body,
        array &$createdTables,
        array &$alteredTables,
        array &$droppedTables,
        array &$issues,
    ): void {
        $n = count($body);

        for ($i = 0; $i < $n; ++$i) {
            $tok = $body[$i];

            if (($tok->id === T_OBJECT_OPERATOR || $tok->id === T_DOUBLE_COLON) && isset($body[$i + 1]) && $body[$i + 1]->id === T_STRING) {
                $method = $body[$i + 1]->text;
                $args = $this->extractCallArgs($body, $i + 2);
                if ($args === null) {
                    continue;
                }

                $firstString = $args !== [] ? $this->extractSimpleString($args[0]) : null;
                $caller = $i > 0 ? $body[$i - 1]->text : '';

                if ($method === 'create' && $firstString !== null && ! in_array($caller, ['StorageSchema'], true)) {
                    // Distinguish Schema::create / $this->create / ->schema()->create from StorageSchema::create('default')
                    $prevContext = $this->precedingCallContext($body, $i);
                    if (! str_contains($prevContext, 'StorageSchema')) {
                        $createdTables[] = $firstString;
                    }
                } elseif ($method === 'table' && $firstString !== null && $this->isSchemaReceiver($body, $i)) {
                    $alteredTables[] = $firstString;
                    if (isset($args[1])) {
                        $this->analyzeTableAlterBlueprint($args[1], $firstString, $issues);
                    }
                } elseif (($method === 'drop' || $method === 'dropIfExists') && $firstString !== null) {
                    $droppedTables[] = $firstString;
                    $issues[] = [
                        'code' => 'incompatible_drop',
                        'message' => "Migration up() drops table '{$firstString}', forbidden in compatible expansion phase.",
                        'detail' => $firstString,
                    ];
                } elseif ($method === 'dropColumn') {
                    $issues[] = [
                        'code' => 'incompatible_drop',
                        'message' => 'Migration up() drops column via Blueprint::dropColumn(), forbidden in compatible expansion phase.',
                        'detail' => $firstString ?? 'column',
                    ];
                } elseif ($method === 'spatialIndex' || $method === 'fullText') {
                    $issues[] = [
                        'code' => 'unsupported_index_type',
                        'message' => "Unsupported Blueprint index type '{$method}()' in W1 schema policy.",
                        'detail' => $method,
                    ];
                } elseif ($method === 'algorithm' && $firstString !== null) {
                    $algo = strtolower($firstString);
                    if (! in_array($algo, self::ALLOWED_INDEX_METHODS, true)) {
                        $issues[] = [
                            'code' => 'unsupported_index_type',
                            'message' => "Unsupported index algorithm '{$algo}'; allowed: ".implode(', ', self::ALLOWED_INDEX_METHODS).'.',
                            'detail' => $algo,
                        ];
                    }
                } elseif (($method === 'index' || $method === 'unique') && isset($args[2])) {
                    $algo = $this->extractSimpleString($args[2]);
                    if ($algo !== null && ! in_array(strtolower($algo), self::ALLOWED_INDEX_METHODS, true)) {
                        $issues[] = [
                            'code' => 'unsupported_index_type',
                            'message' => "Unsupported index algorithm '{$algo}' in {$method}().",
                            'detail' => strtolower($algo),
                        ];
                    }
                } elseif (($method === 'statement' || $method === 'unprepared') && $args !== []) {
                    $sql = $this->concatStringArg($args[0]);
                    if ($sql !== null) {
                        $this->analyzeSqlString($sql, $createdTables, $alteredTables, $droppedTables, $issues);
                    }
                } elseif ($method === 'connection' && $firstString !== null && $i > 0 && in_array($body[$i - 1]->text, ['DB', 'Schema'], true)) {
                    $issues[] = [
                        'code' => 'connection_mismatch',
                        'message' => "Migration hardcodes explicit connection '{$firstString}' inside up().",
                        'detail' => $firstString,
                    ];
                }
            }
        }
    }

    /**
     * Inspects Blueprint closure inside Schema::table($table, fn (Blueprint $t) => ...) for
     * incompatible expansion changes (NOT NULL without default on existing rows, type change, dropColumn).
     *
     * @param  list<PhpToken>  $argTokens
     * @param  list<array{code: string, message: string, detail?: string}>  $issues
     */
    private function analyzeTableAlterBlueprint(array $argTokens, string $table, array &$issues): void
    {
        $n = count($argTokens);
        // Walk each statement inside the closure separated by ';'
        $stmt = [];
        for ($i = 0; $i <= $n; ++$i) {
            if ($i === $n || $argTokens[$i]->text === ';') {
                $this->analyzeBlueprintAlterStatement($stmt, $table, $issues);
                $stmt = [];
                continue;
            }
            $stmt[] = $argTokens[$i];
        }
    }

    /**
     * @param  list<PhpToken>  $stmt
     * @param  list<array{code: string, message: string, detail?: string}>  $issues
     */
    private function analyzeBlueprintAlterStatement(array $stmt, string $table, array &$issues): void
    {
        $columnMethods = [
            'string', 'char', 'text', 'mediumText', 'longText',
            'integer', 'bigInteger', 'smallInteger', 'tinyInteger', 'unsignedBigInteger', 'unsignedInteger',
            'boolean', 'decimal', 'float', 'double', 'uuid', 'json', 'jsonb', 'date', 'dateTime', 'timestamp', 'timestampTz',
        ];
        $calls = [];
        $firstColumnName = null;
        $nullableExplicitFalse = false;
        $hasNullableTrue = false;
        $hasDefault = false;
        $hasChange = false;

        for ($i = 0, $n = count($stmt); $i < $n; ++$i) {
            if ($stmt[$i]->id === T_OBJECT_OPERATOR && isset($stmt[$i + 1]) && $stmt[$i + 1]->id === T_STRING) {
                $m = $stmt[$i + 1]->text;
                $args = $this->extractCallArgs($stmt, $i + 2) ?? [];
                $calls[] = $m;

                if (in_array($m, $columnMethods, true) && $firstColumnName === null && isset($args[0])) {
                    $firstColumnName = $this->extractSimpleString($args[0]);
                } elseif ($m === 'nullable') {
                    if ($args === [] || (isset($args[0][0]) && strtolower($args[0][0]->text) === 'true')) {
                        $hasNullableTrue = true;
                    } elseif (isset($args[0][0]) && strtolower($args[0][0]->text) === 'false') {
                        $nullableExplicitFalse = true;
                    }
                } elseif ($m === 'default' || $m === 'useCurrent') {
                    $hasDefault = true;
                } elseif ($m === 'change') {
                    $hasChange = true;
                }
            }
        }

        if ($firstColumnName === null) {
            return;
        }

        if ($hasChange) {
            $issues[] = [
                'code' => 'incompatible_type_change',
                'message' => "Altering column '{$table}.{$firstColumnName}' via ->change() requires compatibility review.",
                'detail' => "{$table}.{$firstColumnName}",
            ];
            if ($nullableExplicitFalse) {
                $issues[] = [
                    'code' => 'incompatible_not_null',
                    'message' => "Setting NOT NULL on existing column '{$table}.{$firstColumnName}' is incompatible with prior rows.",
                    'detail' => "{$table}.{$firstColumnName}",
                ];
            }

            return;
        }

        if (! $hasNullableTrue && ! $hasDefault) {
            $issues[] = [
                'code' => 'incompatible_not_null',
                'message' => "Adding NOT NULL column '{$table}.{$firstColumnName}' without DEFAULT breaks existing rows in expansion phase.",
                'detail' => "{$table}.{$firstColumnName}",
            ];
        }
    }

    /**
     * @param  list<string>  $createdTables
     * @param  list<string>  $alteredTables
     * @param  list<string>  $droppedTables
     * @param  list<array{code: string, message: string, detail?: string}>  $issues
     */
    private function analyzeSqlString(
        string $sql,
        array &$createdTables,
        array &$alteredTables,
        array &$droppedTables,
        array &$issues,
    ): void {
        $tokens = SqlTokenLexer::tokenize($sql);
        foreach (SqlTokenLexer::splitStatements($tokens) as $stmt) {
            if ($stmt === []) {
                continue;
            }
            $first = $stmt[0]['upper'];
            $words = array_values(array_map(static fn (array $t): string => $t['upper'], $stmt));

            if (in_array($first, ['BEGIN', 'COMMIT', 'ROLLBACK'], true)
                || ($first === 'START' && ($words[1] ?? '') === 'TRANSACTION')) {
                $issues[] = [
                    'code' => 'explicit_transaction_control',
                    'message' => "Explicit transaction control '{$first}' is forbidden inside migration up().",
                    'detail' => $first,
                ];
                continue;
            }

            if (in_array('CONCURRENTLY', $words, true)
                && in_array($first, ['CREATE', 'DROP', 'REINDEX'], true)) {
                $issues[] = [
                    'code' => 'concurrent_index_forbidden',
                    'message' => 'CONCURRENTLY index operations cannot run inside W1 transactional migrations.',
                    'detail' => implode(' ', array_slice($words, 0, 5)),
                ];
            }

            // CREATE [UNIQUE] INDEX ... USING <method>
            if ($first === 'CREATE' && in_array('INDEX', $words, true)) {
                $usingPos = array_search('USING', $words, true);
                if ($usingPos !== false && isset($stmt[$usingPos + 1])) {
                    $method = strtolower($stmt[$usingPos + 1]['value']);
                    if (! in_array($method, self::ALLOWED_INDEX_METHODS, true)) {
                        $issues[] = [
                            'code' => 'unsupported_index_type',
                            'message' => "Unsupported PostgreSQL index access method 'USING {$method}'.",
                            'detail' => $method,
                        ];
                    }
                }
            }

            if ($first === 'CREATE' && ($words[1] ?? '') === 'TABLE') {
                $idx = 2;
                if (($words[$idx] ?? '') === 'IF' && ($words[$idx + 1] ?? '') === 'NOT' && ($words[$idx + 2] ?? '') === 'EXISTS') {
                    $idx += 3;
                }
                if (isset($stmt[$idx])) {
                    $createdTables[] = $stmt[$idx]['value'];
                }
            }

            if ($first === 'DROP' && ($words[1] ?? '') === 'TABLE') {
                $idx = 2;
                if (($words[$idx] ?? '') === 'IF' && ($words[$idx + 1] ?? '') === 'EXISTS') {
                    $idx += 2;
                }
                $tbl = $stmt[$idx]['value'] ?? 'unknown';
                $droppedTables[] = $tbl;
                $issues[] = [
                    'code' => 'incompatible_drop',
                    'message' => "SQL DROP TABLE '{$tbl}' is forbidden in compatible expansion phase.",
                    'detail' => $tbl,
                ];
            }

            if ($first === 'ALTER' && ($words[1] ?? '') === 'TABLE') {
                $idx = 2;
                if (($words[$idx] ?? '') === 'IF' && ($words[$idx + 1] ?? '') === 'EXISTS') {
                    $idx += 2;
                }
                $tbl = $stmt[$idx]['value'] ?? 'unknown';
                $alteredTables[] = $tbl;

                for ($k = $idx + 1, $m = count($words); $k < $m; ++$k) {
                    if ($words[$k] === 'DROP' && ($words[$k + 1] ?? '') === 'COLUMN') {
                        $issues[] = [
                            'code' => 'incompatible_drop',
                            'message' => "SQL ALTER TABLE {$tbl} DROP COLUMN is forbidden in compatible expansion phase.",
                            'detail' => $tbl,
                        ];
                    }
                    if ($words[$k] === 'ALTER' && ($words[$k + 1] ?? '') === 'COLUMN') {
                        $rest = array_slice($words, $k + 2, 6);
                        if (in_array('TYPE', $rest, true)) {
                            $issues[] = [
                                'code' => 'incompatible_type_change',
                                'message' => "SQL ALTER TABLE {$tbl} ALTER COLUMN ... TYPE is incompatible in expansion phase.",
                                'detail' => $tbl,
                            ];
                        }
                        if (in_array('SET', $rest, true) && in_array('NOT', $rest, true) && in_array('NULL', $rest, true)) {
                            $issues[] = [
                                'code' => 'incompatible_not_null',
                                'message' => "SQL ALTER TABLE {$tbl} SET NOT NULL is incompatible over existing rows.",
                                'detail' => $tbl,
                            ];
                        }
                    }
                    if ($words[$k] === 'ADD' && ($words[$k + 1] ?? '') === 'COLUMN') {
                        $tail = array_slice($words, $k + 2);
                        $hasNotNull = false;
                        for ($j = 0, $tn = count($tail); $j < $tn - 1; ++$j) {
                            if ($tail[$j] === 'NOT' && $tail[$j + 1] === 'NULL') {
                                $hasNotNull = true;
                                break;
                            }
                        }
                        if ($hasNotNull && ! in_array('DEFAULT', $tail, true)) {
                            $issues[] = [
                                'code' => 'incompatible_not_null',
                                'message' => "SQL ALTER TABLE {$tbl} ADD COLUMN ... NOT NULL without DEFAULT breaks old rows.",
                                'detail' => $tbl,
                            ];
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return ?list<list<PhpToken>>
     */
    private function extractCallArgs(array $tokens, int $parenIndex): ?array
    {
        if (! isset($tokens[$parenIndex]) || $tokens[$parenIndex]->text !== '(') {
            return null;
        }
        $args = [];
        $current = [];
        $depth = 0;

        for ($i = $parenIndex, $n = count($tokens); $i < $n; ++$i) {
            $t = $tokens[$i];
            if ($t->text === '(' || $t->text === '[' || $t->text === '{') {
                ++$depth;
                if ($depth === 1 && $t->text === '(') {
                    continue;
                }
            } elseif ($t->text === ')' || $t->text === ']' || $t->text === '}') {
                --$depth;
                if ($depth === 0) {
                    if ($current !== []) {
                        $args[] = $current;
                    }

                    return $args;
                }
            } elseif ($t->text === ',' && $depth === 1) {
                $args[] = $current;
                $current = [];
                continue;
            }
            $current[] = $t;
        }

        return null;
    }

    /** @param list<PhpToken> $tokens */
    private function extractSimpleString(array $tokens): ?string
    {
        if (count($tokens) === 1 && $tokens[0]->id === T_CONSTANT_ENCAPSED_STRING) {
            return $this->unquotePhpString($tokens[0]->text);
        }

        return null;
    }

    /** @param list<PhpToken> $tokens */
    private function concatStringArg(array $tokens): ?string
    {
        $parts = [];
        foreach ($tokens as $tok) {
            if ($tok->id === T_CONSTANT_ENCAPSED_STRING) {
                $parts[] = $this->unquotePhpString($tok->text);
            } elseif ($tok->text === '.') {
                continue;
            } else {
                // Keep literal prefix/suffix parts if concatenated with expressions (e.g., table vars)
                $parts[] = ' __expr__ ';
            }
        }

        return $parts === [] ? null : implode('', $parts);
    }

    /** @param list<PhpToken> $body */
    private function precedingCallContext(array $body, int $opIndex): string
    {
        $start = max(0, $opIndex - 6);
        $slice = array_slice($body, $start, $opIndex - $start);

        return implode('', array_map(static fn (PhpToken $t): string => $t->text, $slice));
    }

    /** @param list<PhpToken> $body */
    private function isSchemaReceiver(array $body, int $opIndex): bool
    {
        $ctx = $this->precedingCallContext($body, $opIndex);

        return str_ends_with($ctx, 'Schema')
            || str_ends_with($ctx, 'schema()')
            || str_ends_with($ctx, 'getSchemaBuilder()')
            || str_ends_with($ctx, '$schema');
    }

    private function unquotePhpString(string $raw): string
    {
        if (strlen($raw) < 2) {
            return $raw;
        }
        $quote = $raw[0];
        $inner = substr($raw, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }

        return stripcslashes($inner);
    }
}
