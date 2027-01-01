<?php

declare(strict_types=1);

namespace Flex\Schema\Analysis;

use PhpToken;

/**
 * Token-based static analyzer for Laravel / Packman migration PHP files.
 * Uses PHP's native PhpToken::tokenize() and SqlTokenLexer (never regex-over-source parsing).
 */
final class MigrationStaticAnalyzer
{
    /** Allowed PostgreSQL index access methods in W1 transactional migrations. */
    private const array ALLOWED_INDEX_METHODS = ['btree', 'gin', 'gist', 'brin'];

    /**
     * @return array{
     *     withinTransaction: bool,
     *     hasTablesFalse: bool,
     *     extendsClass: ?string,
     *     declaredConnection: ?string,
     *     physicalCreates: array<int, true>,
     *     createdTables: list<string>,
     *     alteredTables: list<string>,
     *     droppedTables: list<string>,
     *     createdIndexes: list<array{name: string, table: string, replaces?: true}>,
     *     unrecognizedEffects: list<string>,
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
                'physicalCreates' => [],
                'createdTables' => [],
                'alteredTables' => [],
                'droppedTables' => [],
                'createdIndexes' => [],
                'unrecognizedEffects' => [],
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
     *     physicalCreates: array<int, true>,
     *     createdTables: list<string>,
     *     alteredTables: list<string>,
     *     droppedTables: list<string>,
     *     createdIndexes: list<array{name: string, table: string, replaces?: true}>,
     *     unrecognizedEffects: list<string>,
     *     issues: list<array{code: string, message: string, detail?: string}>,
     * }
     */
    public function analyzeSource(string $source): array
    {
        $raw = PhpToken::tokenize($source);
        $tokens = [];
        foreach ($raw as $tok) {
            if (in_array($tok->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $tokens[] = $tok;
        }

        $withinTransaction = true;
        $hasTablesFalse = false;
        $extendsClass = null;
        $declaredConnection = null;
        $physicalCreates = [];
        $createdTables = [];
        $alteredTables = [];
        $droppedTables = [];
        $createdIndexes = [];
        $droppedIndexes = [];
        $unrecognizedEffects = [];
        $issues = [];

        $count = count($tokens);
        /** @var array<string, array{params: list<string>, body: list<PhpToken>}> $methods */
        $methods = [];

        // Pass 1: collect class metadata and all method bodies (so helper methods called from up() can be analyzed).
        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];

            if ($tok->id === T_EXTENDS && $extendsClass === null && isset($tokens[$i + 1])) {
                $parts = explode('\\', $tokens[$i + 1]->text);
                $lastPart = end($parts);
                $extendsClass = $lastPart !== '' ? $lastPart : null;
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
                $params = $this->extractMethodParamNames($tokens, $i + 2);
                $body = $this->extractBraceBlock($tokens, $i + 2);
                if ($body !== null) {
                    $methods[$fnName] = ['params' => $params, 'body' => $body];
                }
            }
        }

        if (isset($methods['hasTables'])) {
            $hasTablesFalse = $this->blockReturnsLiteral($methods['hasTables']['body'], 'false');
        }
        if (isset($methods['getConnection'])) {
            $declaredConnection = $this->blockReturnsString($methods['getConnection']['body']);
        }
        if (isset($methods['up'])) {
            $this->analyzeMethodBody(
                body: $methods['up']['body'],
                methods: $methods,
                callStack: ['up' => true],
                stringVars: [],
                physicalCreates: $physicalCreates,
                createdTables: $createdTables,
                alteredTables: $alteredTables,
                droppedTables: $droppedTables,
                createdIndexes: $createdIndexes,
                droppedIndexes: $droppedIndexes,
                unrecognizedEffects: $unrecognizedEffects,
                issues: $issues,
            );
        }

        return [
            'withinTransaction' => $withinTransaction,
            'hasTablesFalse' => $hasTablesFalse,
            'extendsClass' => $extendsClass,
            'declaredConnection' => $declaredConnection,
            // Preserve CREATE multiplicity so PlanSchema detects duplicate physical table/index creation within one file (T02-R1-03 / T02v2-R1-02).
            'physicalCreates' => $physicalCreates,
            'createdTables' => $createdTables,
            'alteredTables' => array_values(array_unique($alteredTables)),
            'droppedTables' => array_values(array_unique($droppedTables)),
            'createdIndexes' => $createdIndexes,
            'unrecognizedEffects' => array_values(array_unique($unrecognizedEffects)),
            'issues' => $issues,
        ];
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return list<string>
     */
    private function extractMethodParamNames(array $tokens, int $parenIndex): array
    {
        $args = $this->extractCallArgs($tokens, $parenIndex);
        if ($args === null) {
            return [];
        }
        $names = [];
        foreach ($args as $paramTokens) {
            foreach ($paramTokens as $tok) {
                if ($tok->id === T_VARIABLE) {
                    $names[] = $tok->text;
                    break;
                }
            }
        }

        return $names;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return ?list<PhpToken>
     */
    private function extractBraceBlock(array $tokens, int $fromIndex): ?array
    {
        $count = count($tokens);
        $open = null;
        for ($i = $fromIndex; $i < $count; $i++) {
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
        for ($i = $open; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '{') {
                $depth++;
                if ($depth === 1) {
                    continue;
                }
            } elseif ($text === '}') {
                $depth--;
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
        for ($i = 0, $n = count($body); $i < $n - 1; $i++) {
            if ($body[$i]->id === T_RETURN && strtolower($body[$i + 1]->text) === $literal) {
                return true;
            }
        }

        return false;
    }

    /** @param list<PhpToken> $body */
    private function blockReturnsString(array $body): ?string
    {
        for ($i = 0, $n = count($body); $i < $n - 1; $i++) {
            if ($body[$i]->id === T_RETURN && $body[$i + 1]->id === T_CONSTANT_ENCAPSED_STRING) {
                return $this->unquotePhpString($body[$i + 1]->text);
            }
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $body
     * @param  array<string, array{params: list<string>, body: list<PhpToken>}>  $methods
     * @param  array<string, true>  $callStack  Active call stack for recursion detection (passed by value so repeated calls re-analyze with new args).
     * @param  array<string, string>  $stringVars
     * @param  array<int, true>  $physicalCreates
     * @param  list<string>  $createdTables
     * @param  list<string>  $alteredTables
     * @param  list<string>  $droppedTables
     * @param  list<array{name: string, table: string, replaces?: true}>  $createdIndexes
     * @param  array<string, true>  $droppedIndexes  Indexes dropped so far and not created again
     * @param  list<string>  $unrecognizedEffects
     * @param  list<array{code: string, message: string, detail?: string}>  $issues
     */
    private function analyzeMethodBody(
        array $body,
        array $methods,
        array $callStack,
        array $stringVars,
        array &$physicalCreates,
        array &$createdTables,
        array &$alteredTables,
        array &$droppedTables,
        array &$createdIndexes,
        array &$droppedIndexes,
        array &$unrecognizedEffects,
        array &$issues,
    ): void {
        $n = count($body);

        for ($i = 0; $i < $n; $i++) {
            $tok = $body[$i];

            // Track simple local string variable assignments: $table = 'sys_settings'; / $blobs = $this->table('blobs'); / wrapTable('...')
            if ($tok->id === T_VARIABLE && isset($body[$i + 1]) && $body[$i + 1]->text === '=') {
                $rhs = $this->extractStatementRhs($body, $i + 2);
                $resolved = $this->resolveSimpleStringExpr($rhs, $stringVars);
                if ($resolved !== null) {
                    $stringVars[$tok->text] = $resolved;
                } elseif (isset($stringVars[$tok->text])) {
                    unset($stringVars[$tok->text]);
                }
            }

            if (($tok->id === T_OBJECT_OPERATOR || $tok->id === T_DOUBLE_COLON) && isset($body[$i + 1]) && $body[$i + 1]->id === T_STRING) {
                $method = $body[$i + 1]->text;
                $args = $this->extractCallArgs($body, $i + 2);
                if ($args === null) {
                    continue;
                }

                $firstString = $args !== [] ? $this->resolveSimpleStringExpr($args[0], $stringVars) : null;
                $caller = $i > 0 ? $body[$i - 1]->text : '';
                $prevContext = $this->precedingCallContext($body, $i);

                // Follow local helper methods ($this->helper(...), self::helper(...), static::helper(...))
                // Re-analyzes every invocation with its actual arguments using an active call stack (T02-R1-07).
                if (
                    in_array($caller, ['$this', 'self', 'static'], true)
                    && isset($methods[$method])
                    && ! in_array($method, ['up', 'down', 'hasTables', 'getConnection'], true)
                ) {
                    if (isset($callStack[$method])) {
                        $unrecognizedEffects[] = "recursive_helper:{$method}";

                        continue;
                    }
                    if (count($callStack) >= 16) {
                        $unrecognizedEffects[] = "helper_depth_exceeded:{$method}";

                        continue;
                    }
                    $helperVars = [];
                    foreach ($methods[$method]['params'] as $pIdx => $pName) {
                        if (isset($args[$pIdx])) {
                            $argVal = $this->resolveSimpleStringExpr($args[$pIdx], $stringVars);
                            if ($argVal === null) {
                                $concatVal = $this->concatStringArg($args[$pIdx], $stringVars);
                                if ($concatVal !== null && ! str_contains($concatVal, '__expr__')) {
                                    $argVal = $concatVal;
                                }
                            }
                            if ($argVal !== null) {
                                $helperVars[$pName] = $argVal;
                            }
                        }
                    }
                    $nextStack = $callStack;
                    $nextStack[$method] = true;
                    $this->analyzeMethodBody(
                        body: $methods[$method]['body'],
                        methods: $methods,
                        callStack: $nextStack,
                        stringVars: $helperVars,
                        physicalCreates: $physicalCreates,
                        createdTables: $createdTables,
                        alteredTables: $alteredTables,
                        droppedTables: $droppedTables,
                        createdIndexes: $createdIndexes,
                        droppedIndexes: $droppedIndexes,
                        unrecognizedEffects: $unrecognizedEffects,
                        issues: $issues,
                    );

                    continue;
                }

                // Delegated schema installers (AzGuard StorageSchema, Vaulter KernelSchema/MediaSchema, Flex ScopeControlSchema)
                if (
                    ($method === 'create' && (str_contains($prevContext, 'StorageSchema') || str_contains($prevContext, 'KernelSchema') || str_contains($prevContext, 'MediaSchema')))
                    || ($method === 'install' && str_contains($prevContext, 'ScopeControlSchema'))
                ) {
                    $unrecognizedEffects[] = "delegated:{$prevContext}->{$method}";

                    continue;
                }

                if ($method === 'create' && $this->isSchemaCreateReceiver($body, $i)) {
                    if ($firstString !== null) {
                        // A literal passed directly to Laravel bypasses the migration's
                        // table-name helper. Track by occurrence for mixed migrations.
                        if ($caller !== '$this' && count($args[0]) === 1 && $args[0][0]->id === T_CONSTANT_ENCAPSED_STRING) {
                            $physicalCreates[count($createdTables)] = true;
                        }
                        $createdTables[] = $firstString;
                    } else {
                        $unrecognizedEffects[] = 'dynamic_create_table';
                    }
                } elseif ($method === 'table' && $this->isSchemaReceiver($body, $i)) {
                    if ($firstString !== null) {
                        $alteredTables[] = $firstString;
                    } else {
                        $unrecognizedEffects[] = 'dynamic_alter_table';
                    }
                    if (isset($args[1])) {
                        $this->analyzeTableAlterBlueprint($args[1], $firstString ?? '__unknown__', $issues);
                    }
                } elseif (($method === 'drop' || $method === 'dropIfExists') && $this->isSchemaCreateReceiver($body, $i)) {
                    $target = $firstString ?? '__unknown__';
                    $droppedTables[] = $target;
                    $issues[] = [
                        'code' => 'incompatible_drop',
                        'message' => "Migration up() drops table '{$target}', forbidden in compatible expansion phase.",
                        'detail' => $target,
                    ];
                } elseif ($method === 'dropColumn') {
                    $issues[] = [
                        'code' => 'incompatible_drop',
                        'message' => 'Migration up() drops column via Blueprint::dropColumn(), forbidden in compatible expansion phase.',
                        'detail' => $firstString ?? 'column',
                    ];
                } elseif ($method === 'rename' && $this->isSchemaReceiver($body, $i)) {
                    $issues[] = [
                        'code' => 'incompatible_rename',
                        'message' => 'Migration up() renames table via Schema::rename(), forbidden in compatible expansion phase.',
                        'detail' => $firstString ?? 'table',
                    ];
                } elseif ($method === 'renameColumn') {
                    $issues[] = [
                        'code' => 'incompatible_rename',
                        'message' => 'Migration up() renames column via Blueprint::renameColumn(), forbidden in compatible expansion phase.',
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
                    $algo = $this->resolveSimpleStringExpr($args[2], $stringVars);
                    if ($algo !== null && ! in_array(strtolower($algo), self::ALLOWED_INDEX_METHODS, true)) {
                        $issues[] = [
                            'code' => 'unsupported_index_type',
                            'message' => "Unsupported index algorithm '{$algo}' in {$method}().",
                            'detail' => strtolower($algo),
                        ];
                    }
                } elseif (($method === 'statement' || $method === 'unprepared') && $args !== []) {
                    $sql = $this->concatStringArg($args[0], $stringVars);
                    if ($sql !== null && trim(str_replace('__expr__', '', $sql)) !== '') {
                        $this->analyzeSqlString($sql, $createdTables, $alteredTables, $droppedTables, $createdIndexes, $droppedIndexes, $issues);
                        if (str_contains($sql, '__expr__') && ! $this->sqlTargetResolved($sql)) {
                            $unrecognizedEffects[] = 'dynamic_sql_statement';
                        }
                    } else {
                        $unrecognizedEffects[] = 'dynamic_sql_statement';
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
        $stmt = [];
        for ($i = 0; $i <= $n; $i++) {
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
        $firstColumnName = null;
        $nullableExplicitFalse = false;
        $hasNullableTrue = false;
        $hasDefault = false;
        $hasChange = false;

        for ($i = 0, $n = count($stmt); $i < $n; $i++) {
            if ($stmt[$i]->id === T_OBJECT_OPERATOR && isset($stmt[$i + 1]) && $stmt[$i + 1]->id === T_STRING) {
                $m = $stmt[$i + 1]->text;
                $args = $this->extractCallArgs($stmt, $i + 2) ?? [];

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
     * @param  list<array{name: string, table: string, replaces?: true}>  $createdIndexes
     * @param  array<string, true>  $droppedIndexes  Indexes dropped so far and not created again
     * @param  list<array{code: string, message: string, detail?: string}>  $issues
     */
    private function analyzeSqlString(
        string $sql,
        array &$createdTables,
        array &$alteredTables,
        array &$droppedTables,
        array &$createdIndexes,
        array &$droppedIndexes,
        array &$issues,
    ): void {
        $tokens = SqlTokenLexer::tokenize($sql);
        foreach ($tokens as $tok) {
            if ($tok['type'] === 'unterminated') {
                $issues[] = [
                    'code' => 'opaque_sql',
                    'message' => 'Unterminated SQL literal, identifier, dollar-quote, or comment cannot be safely analyzed.',
                    'detail' => $tok['value'],
                ];
            }
        }
        foreach (SqlTokenLexer::splitStatements($tokens) as $stmt) {
            if ($stmt === []) {
                continue;
            }
            $first = $stmt[0]['upper'];
            $words = array_map(static fn (array $t): string => $t['upper'], $stmt);

            if (in_array($first, ['DO', 'EXECUTE', 'CALL'], true)) {
                $issues[] = [
                    'code' => 'opaque_sql',
                    'message' => "Opaque SQL statement '{$first}' cannot be safely analyzed.",
                    'detail' => implode(' ', array_slice($words, 0, 4)),
                ];

                continue;
            }

            if ($first === 'CREATE') {
                $orReplace = ($words[1] ?? '') === 'OR' && ($words[2] ?? '') === 'REPLACE';
                $target = $words[$orReplace ? 3 : 1] ?? '';
                if ($target === 'PROCEDURE' || $target === 'RULE') {
                    $issues[] = [
                        'code' => 'opaque_sql',
                        'message' => "Opaque SQL statement 'CREATE {$target}' cannot be safely analyzed.",
                        'detail' => implode(' ', array_slice($words, 0, 5)),
                    ];

                    continue;
                }
                if ($target === 'FUNCTION' && ! $this->isSafeReadOnlyTriggerFunction($stmt, $words, $orReplace)) {
                    $issues[] = [
                        'code' => 'opaque_sql',
                        'message' => "Opaque SQL statement 'CREATE FUNCTION' cannot be safely analyzed.",
                        'detail' => implode(' ', array_slice($words, 0, 5)),
                    ];

                    continue;
                }
            }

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

            // CREATE [UNIQUE] INDEX [CONCURRENTLY] [IF NOT EXISTS] <index_name> ON [ONLY] [schema.]<table> [USING <method>] ...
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

                $indexPos = array_search('INDEX', $words, true);
                if ($indexPos !== false) {
                    $idx = $indexPos + 1;
                    if (($words[$idx] ?? '') === 'CONCURRENTLY') {
                        $idx++;
                    }
                    if (($words[$idx] ?? '') === 'IF' && ($words[$idx + 1] ?? '') === 'NOT' && ($words[$idx + 2] ?? '') === 'EXISTS') {
                        $idx += 3;
                    }
                    $indexName = null;
                    if (isset($stmt[$idx]) && ($words[$idx] ?? '') !== 'ON') {
                        $candidate = trim($stmt[$idx]['value'], '"');
                        if ($candidate !== '' && ! str_contains($candidate, '__expr__')) {
                            $indexName = $candidate;
                        }
                        $idx++;
                    }
                    $onPos = null;
                    for ($j = $idx, $sn = count($words); $j < $sn; $j++) {
                        if ($words[$j] === 'ON') {
                            $onPos = $j;
                            break;
                        }
                    }
                    if ($onPos !== null) {
                        $tblIdx = $onPos + 1;
                        if (($words[$tblIdx] ?? '') === 'ONLY') {
                            $tblIdx++;
                        }
                        if (isset($stmt[$tblIdx + 2]) && $stmt[$tblIdx + 1]['value'] === '.') {
                            $tblIdx += 2;
                        }
                        $tbl = isset($stmt[$tblIdx]) ? trim($stmt[$tblIdx]['value'], '"') : '';
                        if ($indexName !== null && $tbl !== '' && ! str_contains($tbl, '__expr__')) {
                            $entry = ['name' => $indexName, 'table' => $tbl];
                            if (isset($droppedIndexes[$indexName])) {
                                $entry['replaces'] = true;
                                unset($droppedIndexes[$indexName]);
                            }
                            $createdIndexes[] = $entry;
                        }
                    }
                }
            }

            if ($first === 'CREATE' && ($words[1] ?? '') === 'TABLE') {
                $idx = 2;
                if (($words[$idx] ?? '') === 'IF' && ($words[$idx + 1] ?? '') === 'NOT' && ($words[$idx + 2] ?? '') === 'EXISTS') {
                    $idx += 3;
                }
                if (isset($stmt[$idx])) {
                    $tbl = trim($stmt[$idx]['value'], '"');
                    if ($tbl !== '' && ! str_contains($tbl, '__expr__')) {
                        $createdTables[] = $tbl;
                    }
                }
            }

            if ($first === 'TRUNCATE'
                || $first === 'CLUSTER'
                || ($first === 'VACUUM' && in_array('FULL', $words, true))) {
                $issues[] = [
                    'code' => 'heavy_table_lock_forbidden',
                    'message' => "SQL '{$first}' takes heavy exclusive table locks and is forbidden in expansion migrations.",
                    'detail' => implode(' ', array_slice($words, 0, 3)),
                ];

                continue;
            }

            if ($first === 'DROP' && ($words[1] ?? '') === 'INDEX') {
                $idx = ($words[2] ?? '') === 'IF' && ($words[3] ?? '') === 'EXISTS' ? 4 : 2;
                if (isset($stmt[$idx]) && count($stmt) === $idx + 1) {
                    $droppedIndexes[trim($stmt[$idx]['value'], '"')] = true;
                }
            }

            if ($first === 'DROP' && ($words[1] ?? '') === 'TABLE') {
                $idx = 2;
                if (($words[$idx] ?? '') === 'IF' && ($words[$idx + 1] ?? '') === 'EXISTS') {
                    $idx += 2;
                }
                $tbl = trim($stmt[$idx]['value'] ?? 'unknown', '"');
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
                if (($words[$idx] ?? '') === 'ONLY') {
                    $idx++;
                }
                $tbl = trim($stmt[$idx]['value'] ?? 'unknown', '"');
                $createdInSameMigration = $tbl !== '' && in_array($tbl, $createdTables, true);
                if ($tbl !== '' && $tbl !== 'unknown' && ! str_contains($tbl, '__expr__') && ! $createdInSameMigration) {
                    $alteredTables[] = $tbl;
                }

                // Split ALTER TABLE actions by top-level commas (PostgreSQL supports optional COLUMN keyword!).
                $actionClauses = $this->splitTopLevelCommaClauses(array_slice($stmt, $idx + 1));
                foreach ($actionClauses as $clause) {
                    if ($clause === []) {
                        continue;
                    }
                    $cw = array_map(static fn (array $t): string => $t['upper'], $clause);
                    $verb = $cw[0];

                    // DROP [COLUMN] [IF EXISTS] <col> (exclude DROP CONSTRAINT / DROP INDEX)
                    if ($verb === 'DROP') {
                        $next = $cw[1] ?? '';
                        if (! in_array($next, ['CONSTRAINT', 'INDEX', ''], true)) {
                            $issues[] = [
                                'code' => 'incompatible_drop',
                                'message' => "SQL ALTER TABLE {$tbl} DROP COLUMN is forbidden in compatible expansion phase.",
                                'detail' => $tbl,
                            ];
                        }

                        continue;
                    }

                    // ALTER [COLUMN] <col> [SET DATA] TYPE ... | SET NOT NULL
                    if ($verb === 'ALTER') {
                        if ($createdInSameMigration) {
                            continue;
                        }
                        $colIdx = ($cw[1] ?? '') === 'COLUMN' ? 2 : 1;
                        $rest = array_slice($cw, $colIdx + 1);
                        if (in_array('TYPE', $rest, true)) {
                            $issues[] = [
                                'code' => 'incompatible_type_change',
                                'message' => "SQL ALTER TABLE {$tbl} ALTER COLUMN ... TYPE is incompatible in expansion phase.",
                                'detail' => $tbl,
                            ];
                        }
                        for ($j = 0, $rn = count($rest); $j <= $rn - 3; $j++) {
                            if ($rest[$j] === 'SET' && $rest[$j + 1] === 'NOT' && $rest[$j + 2] === 'NULL') {
                                $issues[] = [
                                    'code' => 'incompatible_not_null',
                                    'message' => "SQL ALTER TABLE {$tbl} SET NOT NULL is incompatible over existing rows.",
                                    'detail' => $tbl,
                                ];
                                break;
                            }
                        }

                        continue;
                    }

                    // ADD [COLUMN] [IF NOT EXISTS] <col> <type> ... NOT NULL without DEFAULT
                    if ($verb === 'ADD') {
                        if ($createdInSameMigration) {
                            continue;
                        }
                        $next = $cw[1] ?? '';
                        if (in_array($next, ['CONSTRAINT', 'PRIMARY', 'UNIQUE', 'FOREIGN', 'CHECK', 'EXCLUDE'], true)) {
                            continue;
                        }
                        $tailStart = $next === 'COLUMN' ? 2 : 1;
                        $tail = array_slice($cw, $tailStart);
                        $hasNotNull = false;
                        for ($j = 0, $tn = count($tail); $j < $tn - 1; $j++) {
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

                        continue;
                    }

                    // RENAME [COLUMN] ... (exclude RENAME CONSTRAINT)
                    if ($verb === 'RENAME' && ($cw[1] ?? '') !== 'CONSTRAINT') {
                        $issues[] = [
                            'code' => 'incompatible_rename',
                            'message' => "SQL ALTER TABLE {$tbl} RENAME is forbidden in compatible expansion phase.",
                            'detail' => $tbl,
                        ];
                    }
                }
            }
        }
    }

    /**
     * Splits SQL token slice on top-level commas (depth 0 parentheses).
     *
     * @param  list<array{type: string, value: string, upper: string}>  $tokens
     * @return list<list<array{type: string, value: string, upper: string}>>
     */
    private function splitTopLevelCommaClauses(array $tokens): array
    {
        $clauses = [];
        $current = [];
        $depth = 0;

        foreach ($tokens as $tok) {
            if ($tok['value'] === '(') {
                $depth++;
            } elseif ($tok['value'] === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($tok['value'] === ',' && $depth === 0) {
                if ($current !== []) {
                    $clauses[] = $current;
                    $current = [];
                }

                continue;
            }
            $current[] = $tok;
        }
        if ($current !== []) {
            $clauses[] = $current;
        }

        return $clauses;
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

        for ($i = $parenIndex, $n = count($tokens); $i < $n; $i++) {
            $t = $tokens[$i];
            if (in_array($t->text, ['(', '[', '{'], true)) {
                $depth++;
                if ($depth === 1 && $t->text === '(') {
                    continue;
                }
            } elseif (in_array($t->text, [')', ']', '}'], true)) {
                $depth--;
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

    /**
     * @param  list<PhpToken>  $body
     * @return list<PhpToken>
     */
    private function extractStatementRhs(array $body, int $start): array
    {
        $rhs = [];
        $depth = 0;
        for ($i = $start, $n = count($body); $i < $n; $i++) {
            $text = $body[$i]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($text === ';' && $depth === 0) {
                break;
            }
            $rhs[] = $body[$i];
        }

        return $rhs;
    }

    /**
     * Resolves a literal string, local string variable, `$this->table('x')`, or `->wrapTable('x')`.
     *
     * @param  list<PhpToken>  $tokens
     * @param  array<string, string>  $stringVars
     */
    private function resolveSimpleStringExpr(array $tokens, array $stringVars): ?string
    {
        if ($tokens === []) {
            return null;
        }
        if (count($tokens) === 1) {
            if ($tokens[0]->id === T_CONSTANT_ENCAPSED_STRING) {
                return $this->unquotePhpString($tokens[0]->text);
            }
            if ($tokens[0]->id === T_VARIABLE && isset($stringVars[$tokens[0]->text])) {
                return $stringVars[$tokens[0]->text];
            }

            return null;
        }

        // Support $this->table('logical'), $this->create('logical', ...), and ->wrapTable('physical')
        $n = count($tokens);
        for ($i = 0; $i < $n - 2; $i++) {
            if (
                $tokens[$i]->id === T_OBJECT_OPERATOR
                && $tokens[$i + 1]->id === T_STRING
                && in_array($tokens[$i + 1]->text, ['table', 'wrapTable', 'create'], true)
            ) {
                $args = $this->extractCallArgs($tokens, $i + 2);
                if ($args !== null && isset($args[0])) {
                    return $this->resolveSimpleStringExpr($args[0], $stringVars);
                }
            }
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

    /**
     * Reconstructs a SQL string from single/double-quoted literals, concatenations, and interpolated variables.
     *
     * @param  list<PhpToken>  $tokens
     * @param  array<string, string>  $stringVars
     */
    private function concatStringArg(array $tokens, array $stringVars): ?string
    {
        $parts = [];
        $inDoubleQuote = false;
        $n = count($tokens);

        for ($i = 0; $i < $n; $i++) {
            $tok = $tokens[$i];
            if ($tok->text === '"' || $tok->id === T_START_HEREDOC || $tok->id === T_END_HEREDOC) {
                if ($tok->id === T_START_HEREDOC) {
                    $inDoubleQuote = true;
                } elseif ($tok->id === T_END_HEREDOC) {
                    $inDoubleQuote = false;
                } else {
                    $inDoubleQuote = ! $inDoubleQuote;
                }

                continue;
            }
            if ($inDoubleQuote) {
                if ($tok->id === T_ENCAPSED_AND_WHITESPACE) {
                    $parts[] = stripcslashes($tok->text);
                } elseif ($tok->id === T_CURLY_OPEN || $tok->text === '}') {
                    continue;
                } elseif ($tok->id === T_VARIABLE) {
                    $parts[] = $stringVars[$tok->text] ?? ' __expr__ ';
                } else {
                    $parts[] = ' __expr__ ';
                }

                continue;
            }

            if ($tok->id === T_CONSTANT_ENCAPSED_STRING) {
                $parts[] = $this->unquotePhpString($tok->text);
            } elseif ($tok->text === '.') {
                continue;
            } elseif ($tok->id === T_VARIABLE && isset($stringVars[$tok->text]) && (! isset($tokens[$i + 1]) || $tokens[$i + 1]->text === '.')) {
                $parts[] = $stringVars[$tok->text];
            } else {
                // Collect a concatenated expression (e.g. $this->db()->getQueryGrammar()->wrapTable('...')) up to the next top-level '.'
                $expr = [];
                $depth = 0;
                for ($j = $i; $j < $n; $j++) {
                    $t = $tokens[$j];
                    if ($t->text === '.' && $depth === 0) {
                        break;
                    }
                    if (in_array($t->text, ['(', '[', '{'], true)) {
                        $depth++;
                    } elseif (in_array($t->text, [')', ']', '}'], true)) {
                        $depth = max(0, $depth - 1);
                    }
                    $expr[] = $t;
                    $i = $j;
                }
                $resolved = $this->resolveSimpleStringExpr($expr, $stringVars);
                $parts[] = $resolved ?? ' __expr__ ';
            }
        }

        return $parts === [] ? null : implode('', $parts);
    }

    private function sqlTargetResolved(string $sql): bool
    {
        $tokens = SqlTokenLexer::tokenize($sql);
        foreach ($tokens as $tok) {
            if ($tok['type'] === 'unterminated') {
                return false;
            }
        }
        foreach (SqlTokenLexer::splitStatements($tokens) as $stmt) {
            if ($stmt === []) {
                continue;
            }
            $first = $stmt[0]['upper'];
            $second = $stmt[1]['upper'] ?? '';
            // Known safe DDL with dynamic constraint/index name after resolved table name
            if (in_array($first, ['CREATE', 'ALTER'], true) && in_array($second, ['TABLE', 'INDEX', 'UNIQUE'], true)) {
                return ! str_contains($stmt[2]['value'] ?? '', '__expr__');
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, value: string, upper: string}>  $stmt
     * @param  list<string>  $words
     */
    private function isSafeReadOnlyTriggerFunction(array $stmt, array $words, bool $orReplace): bool
    {
        if ($orReplace) {
            return false;
        }

        $returnsPos = array_search('RETURNS', $words, true);
        if ($returnsPos === false || ($words[$returnsPos + 1] ?? '') !== 'TRIGGER') {
            return false;
        }

        $asPos = array_search('AS', $words, true);
        if ($asPos === false) {
            return false;
        }

        $bodies = [];
        for ($j = $asPos + 1, $sn = count($stmt); $j < $sn; $j++) {
            if ($stmt[$j]['type'] === 'string') {
                $bodies[] = $stmt[$j]['value'];
            }
        }
        if ($bodies === []) {
            return false;
        }

        $forbidden = [
            'EXECUTE', 'DROP', 'TRUNCATE', 'ALTER', 'DELETE', 'UPDATE', 'INSERT',
            'COPY', 'CALL', 'VACUUM', 'CLUSTER', 'GRANT', 'REVOKE', 'SET', 'DO', 'CREATE',
        ];
        foreach ($bodies as $body) {
            foreach (SqlTokenLexer::tokenize($body) as $tok) {
                if ($tok['type'] === 'unterminated') {
                    return false;
                }
                if (($tok['type'] === 'word' || $tok['type'] === 'ident') && in_array($tok['upper'], $forbidden, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param list<PhpToken> $body */
    private function precedingCallContext(array $body, int $opIndex): string
    {
        $start = max(0, $opIndex - 6);
        $slice = array_slice($body, $start, $opIndex - $start);

        return implode('', array_map(static fn (PhpToken $t): string => $t->text, $slice));
    }

    /** @param list<PhpToken> $body */
    private function isSchemaCreateReceiver(array $body, int $opIndex): bool
    {
        $ctx = $this->precedingCallContext($body, $opIndex);
        if (str_contains($ctx, 'StorageSchema') || str_contains($ctx, 'KernelSchema') || str_contains($ctx, 'MediaSchema')) {
            return false;
        }

        return str_ends_with($ctx, '$this')
            || str_ends_with($ctx, 'Schema')
            || str_ends_with($ctx, 'schema()')
            || str_ends_with($ctx, 'getSchemaBuilder()')
            || str_ends_with($ctx, '$schema');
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
