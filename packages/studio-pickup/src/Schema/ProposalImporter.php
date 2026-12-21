<?php

declare(strict_types=1);

namespace Studio\Pickup\Schema;

use FlexCMS\SchemaTool\CompileType;
use Studio\Pickup\Exceptions\SchemaCompileException;
use Studio\Pickup\Types\Field;
use Studio\Pickup\Types\TypeDefinition;

/**
 * Imports a Filament studio-mode FormProposal into a verifiable PHP unified diff and updated TypeDefinition,
 * then runs the exact same off-web CompileType compiler used for Git PHP definitions and verifies that
 * recompiling the patched PHP source reproduces the identical planDigest.
 */
final readonly class ProposalImporter
{
    public const string DEFAULT_SOURCE_RELATIVE_PATH = 'packages/studio-pickup/src/Types/PickupPointType.php';

    public function __construct(
        private CompileType $compiler = new CompileType(),
    ) {}

    /**
     * @param  array<string, string>  $existingPrefixOwners
     */
    public function handle(
        FormProposal $proposal,
        TypeDefinition $baseType,
        SchemaSnapshot $previousLock,
        string $generatorVersion = CompileType::GENERATOR_VERSION,
        array $existingPrefixOwners = [],
        bool $inWebContext = false,
        ?string $basePhpSource = null,
        string $sourceRelativePath = self::DEFAULT_SOURCE_RELATIVE_PATH,
    ): ChangePlan {
        if ($inWebContext || $proposal->executeDirectDdl || $proposal->channel === 'web_panel') {
            throw new SchemaCompileException(
                'web_ddl_forbidden',
                'Direct DDL or schema writes from the web/Filament panel process are strictly forbidden.',
                ['channel' => $proposal->channel, 'executeDirectDdl' => $proposal->executeDirectDdl],
            );
        }

        if (! hash_equals($previousLock->digest, $proposal->baseDigest)) {
            throw new SchemaCompileException(
                'stale_proposal_digest',
                "Form proposal base digest '{$proposal->baseDigest}' does not match current schema.lock digest '{$previousLock->digest}'.",
                [
                    'expected' => $previousLock->digest,
                    'actual' => $proposal->baseDigest,
                    'fieldId' => $proposal->fieldId,
                ],
            );
        }

        if (! in_array($proposal->operation, FormProposal::ALLOWED_OPERATIONS, true)) {
            throw new SchemaCompileException(
                'disallowed_proposal_operation',
                "Form proposal operation '{$proposal->operation}' is not permitted.",
                ['operation' => $proposal->operation, 'allowed' => FormProposal::ALLOWED_OPERATIONS],
            );
        }

        // Verify normalized baseType matches previousLock->digest BEFORE applying any proposal
        $baseCompiled = $this->compiler->handle(
            type: $baseType,
            previous: null,
            generatorVersion: $generatorVersion,
            selectedPrefix: $baseType->tablePrefix,
            existingPrefixOwners: $existingPrefixOwners,
            inWebContext: $inWebContext,
        );
        if (! hash_equals($previousLock->digest, $baseCompiled->lock->digest)) {
            throw new SchemaCompileException(
                'base_type_lock_mismatch',
                "Base TypeDefinition digest '{$baseCompiled->lock->digest}' does not match previous schema.lock digest '{$previousLock->digest}'.",
                [
                    'lockDigest' => $previousLock->digest,
                    'baseTypeDigest' => $baseCompiled->lock->digest,
                    'baseTypeVersion' => $baseType->schemaVersion,
                    'lockVersion' => $previousLock->schemaVersion,
                ],
            );
        }

        $fields = $baseType->fields;
        $nextVersion = $baseType->schemaVersion;
        $addedField = null;
        $newLabel = null;
        $newExposeAs = null;

        if ($proposal->operation === 'add_field') {
            if ($baseType->fieldById($proposal->fieldId) !== null) {
                throw new SchemaCompileException(
                    'duplicate_field_id',
                    "Field ID '{$proposal->fieldId}' already exists in type '{$baseType->typeKey}'.",
                    ['fieldId' => $proposal->fieldId],
                );
            }

            $payload = $proposal->payload;
            $column = (string) ($payload['column'] ?? '');
            $kind = (string) ($payload['kind'] ?? 'text');
            $max = isset($payload['max']) ? (int) $payload['max'] : 120;
            $label = (string) ($payload['label'] ?? $proposal->fieldId);
            $requiredOnCreate = (bool) ($payload['requiredOnCreate'] ?? false);
            $nullableDuringTransition = (bool) ($payload['nullableDuringTransition'] ?? false);
            $exposeAs = array_key_exists('exposeAs', $payload)
                ? ($payload['exposeAs'] !== null ? (string) $payload['exposeAs'] : null)
                : null;
            $implicitExpose = (bool) ($payload['implicitExpose'] ?? false);
            $checkName = isset($payload['checkName']) ? (string) $payload['checkName'] : null;
            $checkExpression = isset($payload['checkExpression']) ? (string) $payload['checkExpression'] : null;

            $nextVersion = $baseType->schemaVersion + 1;
            $field = match ($kind) {
                'text' => Field::text(id: $proposal->fieldId, column: $column, max: $max),
                'integer' => Field::integer(
                    id: $proposal->fieldId,
                    column: $column,
                    min: isset($payload['rangeMin']) ? (int) $payload['rangeMin'] : null,
                    max: isset($payload['rangeMax']) ? (int) $payload['rangeMax'] : null,
                    unit: isset($payload['unit']) ? (string) $payload['unit'] : null,
                ),
                default => throw new SchemaCompileException(
                    'unsupported_field_kind',
                    "Unsupported proposal field kind '{$kind}'.",
                    ['kind' => $kind, 'fieldId' => $proposal->fieldId],
                ),
            };

            $field = $field
                ->label($label)
                ->requiredOnCreate($requiredOnCreate)
                ->sinceVersion($nextVersion);

            if ($nullableDuringTransition) {
                $field = $field->nullableDuringTransition(true);
            } else {
                $field = $field->notNull();
            }

            if ($implicitExpose) {
                $field = $field->withImplicitExposure(true);
            } elseif ($exposeAs !== null) {
                $field = $field->exposeAs($exposeAs);
            } else {
                $field = $field->hidden();
            }

            if ($checkName !== null && $checkExpression !== null) {
                $field = $field->check($checkName, $checkExpression);
            }

            $fields[] = $field;
            $addedField = $field;
        } elseif ($proposal->operation === 'rename_label') {
            $newLabel = (string) ($proposal->payload['label'] ?? '');
            if (trim($newLabel) === '') {
                throw new SchemaCompileException('invalid_label', 'New field label must be non-empty.', ['fieldId' => $proposal->fieldId]);
            }
            $found = false;
            $fields = array_map(static function (Field $f) use ($proposal, $newLabel, &$found): Field {
                if ($f->id === $proposal->fieldId) {
                    $found = true;

                    return $f->label($newLabel);
                }

                return $f;
            }, $fields);
            if (! $found) {
                throw new SchemaCompileException(
                    'unknown_field_id',
                    "Unknown field ID '{$proposal->fieldId}' in rename_label proposal.",
                    ['fieldId' => $proposal->fieldId],
                );
            }
        } elseif ($proposal->operation === 'expose_field' || $proposal->operation === 'hide_field') {
            $newExposeAs = $proposal->operation === 'expose_field'
                ? (isset($proposal->payload['exposeAs']) ? (string) $proposal->payload['exposeAs'] : null)
                : null;
            if ($proposal->operation === 'expose_field' && ($newExposeAs === null || trim($newExposeAs) === '')) {
                throw new SchemaCompileException(
                    'implicit_public_exposure',
                    "expose_field proposal for '{$proposal->fieldId}' must declare an explicit exposeAs name.",
                    ['fieldId' => $proposal->fieldId],
                );
            }
            $found = false;
            $fields = array_map(static function (Field $f) use ($proposal, $newExposeAs, &$found): Field {
                if ($f->id === $proposal->fieldId) {
                    $found = true;

                    return $newExposeAs !== null ? $f->exposeAs($newExposeAs) : $f->hidden();
                }

                return $f;
            }, $fields);
            if (! $found) {
                throw new SchemaCompileException(
                    'unknown_field_id',
                    "Unknown field ID '{$proposal->fieldId}' in {$proposal->operation} proposal.",
                    ['fieldId' => $proposal->fieldId],
                );
            }
        }

        $updatedType = $baseType->withFields($fields, $nextVersion);
        $compiled = $this->compiler->handle(
            type: $updatedType,
            previous: $previousLock,
            generatorVersion: $generatorVersion,
            selectedPrefix: $baseType->tablePrefix,
            existingPrefixOwners: $existingPrefixOwners,
            inWebContext: $inWebContext,
        );

        $sourcePhp = $basePhpSource ?? $this->loadDefaultBasePhpSource($baseType->schemaVersion);
        $updatedPhpSource = $this->transformPhpSource(
            source: $sourcePhp,
            proposal: $proposal,
            nextVersion: $nextVersion,
            addedField: $addedField,
            newLabel: $newLabel,
            newExposeAs: $newExposeAs,
        );

        $this->verifyRoundTripCompilation(
            patchedPhpSource: $updatedPhpSource,
            targetVersion: $nextVersion,
            previousLock: $previousLock,
            generatorVersion: $generatorVersion,
            selectedPrefix: $baseType->tablePrefix,
            existingPrefixOwners: $existingPrefixOwners,
            expectedPlanDigest: $compiled->planDigest,
        );

        $unifiedDiff = self::buildUnifiedDiff($sourceRelativePath, $sourcePhp, $updatedPhpSource);

        return new ChangePlan(
            lock: $compiled->lock,
            lockJson: $compiled->lockJson,
            previousDigest: $compiled->previousDigest,
            diff: $compiled->diff,
            migrationFilename: $compiled->migrationFilename,
            migrationPhp: $compiled->migrationPhp,
            sqlStatements: $compiled->sqlStatements,
            generatedFieldsPhp: $compiled->generatedFieldsPhp,
            formRules: $compiled->formRules,
            readableFields: $compiled->readableFields,
            affectedViews: $compiled->affectedViews,
            planDigest: $compiled->planDigest,
            phpPatch: $unifiedDiff,
        );
    }

    private function loadDefaultBasePhpSource(int $schemaVersion): string
    {
        $packageRoot = dirname(__DIR__, 2);
        $path = $schemaVersion === 1
            ? $packageRoot.'/tests/Fixtures/v1-code/PickupPointType.php'
            : $packageRoot.'/src/Types/PickupPointType.php';

        $content = file_get_contents($path);
        if ($content === false) {
            throw new SchemaCompileException(
                'base_php_source_missing',
                "Unable to load base PHP source for schemaVersion {$schemaVersion} from '{$path}'.",
                ['path' => $path, 'schemaVersion' => $schemaVersion],
            );
        }

        return $content;
    }

    private function transformPhpSource(
        string $source,
        FormProposal $proposal,
        int $nextVersion,
        ?Field $addedField,
        ?string $newLabel,
        ?string $newExposeAs,
    ): string {
        $tokens = $this->tokenizeWithOffsets($source);

        if ($proposal->operation === 'add_field' && $addedField !== null) {
            $edits = [];

            // 1. Update describe(int $version = N) default and allowed versions list
            $describeEdits = $this->planDescribeVersionEdits($tokens, $nextVersion);
            foreach ($describeEdits as $edit) {
                $edits[] = $edit;
            }

            // 2. Insert rendered Field::* expression before closing `];` of `$fields = [...]`
            $fieldsRange = $this->findFieldsArrayBounds($tokens);
            $insertAt = $this->lineStartOffset($source, $fieldsRange['closeOffset']);
            $fieldSnippet = $this->renderFieldExpression($addedField, '            ').",\n";
            $edits[] = [
                'start' => $insertAt,
                'end' => $insertAt,
                'replacement' => $fieldSnippet,
            ];

            return $this->applyByteEdits($source, $edits);
        }

        $itemSpan = $this->findFieldItemTokens($tokens, $proposal->fieldId);
        if ($itemSpan === null) {
            throw new SchemaCompileException(
                'source_field_not_found',
                "Unable to locate field '{$proposal->fieldId}' in base PHP source via tokenizer.",
                ['fieldId' => $proposal->fieldId, 'operation' => $proposal->operation],
            );
        }

        if ($proposal->operation === 'rename_label' && $newLabel !== null) {
            $labelCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'label');
            if ($labelCall === null) {
                throw new SchemaCompileException(
                    'source_method_not_found',
                    "Unable to locate ->label(...) on field '{$proposal->fieldId}' in base PHP source.",
                    ['fieldId' => $proposal->fieldId],
                );
            }

            return $this->applyByteEdits($source, [[
                'start' => $labelCall['argsStartOffset'],
                'end' => $labelCall['argsEndOffset'],
                'replacement' => var_export($newLabel, true),
            ]]);
        }

        if ($proposal->operation === 'expose_field' && $newExposeAs !== null) {
            $exposeCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'exposeAs');
            if ($exposeCall !== null) {
                return $this->applyByteEdits($source, [[
                    'start' => $exposeCall['argsStartOffset'],
                    'end' => $exposeCall['argsEndOffset'],
                    'replacement' => var_export($newExposeAs, true),
                ]]);
            }
            $hiddenCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'hidden');
            if ($hiddenCall !== null) {
                return $this->applyByteEdits($source, [[
                    'start' => $hiddenCall['nameStartOffset'],
                    'end' => $hiddenCall['closeParenEndOffset'],
                    'replacement' => 'exposeAs('.var_export($newExposeAs, true).')',
                ]]);
            }
            $sinceCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'sinceVersion');
            if ($sinceCall === null) {
                throw new SchemaCompileException('source_method_not_found', "Unable to locate ->sinceVersion(...) on '{$proposal->fieldId}'.");
            }
            $insertAt = $this->lineStartOffset($source, $sinceCall['arrowStartOffset']);

            return $this->applyByteEdits($source, [[
                'start' => $insertAt,
                'end' => $insertAt,
                'replacement' => '                ->exposeAs('.var_export($newExposeAs, true).")\n",
            ]]);
        }

        if ($proposal->operation === 'hide_field') {
            $exposeCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'exposeAs');
            if ($exposeCall !== null) {
                return $this->applyByteEdits($source, [[
                    'start' => $exposeCall['nameStartOffset'],
                    'end' => $exposeCall['closeParenEndOffset'],
                    'replacement' => 'hidden()',
                ]]);
            }
            $hiddenCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'hidden');
            if ($hiddenCall !== null) {
                return $source;
            }
            $sinceCall = $this->findChainedMethodCall($tokens, $itemSpan['startIdx'], $itemSpan['endIdx'], 'sinceVersion');
            if ($sinceCall === null) {
                throw new SchemaCompileException('source_method_not_found', "Unable to locate ->sinceVersion(...) on '{$proposal->fieldId}'.");
            }
            $insertAt = $this->lineStartOffset($source, $sinceCall['arrowStartOffset']);

            return $this->applyByteEdits($source, [[
                'start' => $insertAt,
                'end' => $insertAt,
                'replacement' => "                ->hidden()\n",
            ]]);
        }

        return $source;
    }

    /**
     * Recompiles the patched PHP source in an isolated temporary namespace and verifies that
     * CompileType reproduces the exact same planDigest.
     *
     * @param  array<string, string>  $existingPrefixOwners
     */
    private function verifyRoundTripCompilation(
        string $patchedPhpSource,
        int $targetVersion,
        SchemaSnapshot $previousLock,
        string $generatorVersion,
        string $selectedPrefix,
        array $existingPrefixOwners,
        string $expectedPlanDigest,
    ): void {
        $tempNs = 'Studio\\Pickup\\Types\\RoundTrip_'.bin2hex(random_bytes(6));
        $isolatedSource = $this->rewriteNamespaceForIsolation($patchedPhpSource, $tempNs);
        $tmpFile = sys_get_temp_dir().'/t07-roundtrip-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($tmpFile, $isolatedSource);
        try {
            require_once $tmpFile;
        } finally {
            @unlink($tmpFile);
        }

        $fqcn = $tempNs.'\\PickupPointType';
        if (! class_exists($fqcn) || ! method_exists($fqcn, 'describe')) {
            throw new SchemaCompileException(
                'proposal_patch_roundtrip_mismatch',
                'Patched PHP source did not define PickupPointType::describe().',
            );
        }

        /** @var TypeDefinition $reloadedType */
        $reloadedType = $fqcn::describe($targetVersion);
        $recompiled = $this->compiler->handle(
            type: $reloadedType,
            previous: $previousLock,
            generatorVersion: $generatorVersion,
            selectedPrefix: $selectedPrefix,
            existingPrefixOwners: $existingPrefixOwners,
            inWebContext: false,
        );

        if (! hash_equals($expectedPlanDigest, $recompiled->planDigest)) {
            throw new SchemaCompileException(
                'proposal_patch_roundtrip_mismatch',
                "Recompiling patched PHP produced planDigest '{$recompiled->planDigest}' instead of expected '{$expectedPlanDigest}'.",
                [
                    'expected' => $expectedPlanDigest,
                    'actual' => $recompiled->planDigest,
                ],
            );
        }
    }

    private function rewriteNamespaceForIsolation(string $phpSource, string $newNamespace): string
    {
        $tokens = $this->tokenizeWithOffsets($phpSource);
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if ($tokens[$i]['id'] !== T_NAMESPACE) {
                continue;
            }
            $semiIdx = $i + 1;
            while ($semiIdx < $count && $tokens[$semiIdx]['text'] !== ';') {
                ++$semiIdx;
            }
            if ($semiIdx >= $count) {
                break;
            }

            $start = $tokens[$i]['offset'];
            $end = $tokens[$semiIdx]['offset'] + strlen($tokens[$semiIdx]['text']);
            $replacement = "namespace {$newNamespace};\n\nuse Studio\\Pickup\\Types\\Field;\nuse Studio\\Pickup\\Types\\TypeDefinition;";

            return $this->applyByteEdits($phpSource, [[
                'start' => $start,
                'end' => $end,
                'replacement' => $replacement,
            ]]);
        }

        throw new SchemaCompileException('source_namespace_not_found', 'Unable to locate namespace declaration in PHP source.');
    }

    private function renderFieldExpression(Field $field, string $indent): string
    {
        $lines = [];
        if ($field->kind === 'integer') {
            $args = [
                'id: '.var_export($field->id, true),
                'column: '.var_export((string) $field->column, true),
            ];
            if ($field->rangeMin !== null) {
                $args[] = 'min: '.$field->rangeMin;
            }
            if ($field->rangeMax !== null) {
                $args[] = 'max: '.$field->rangeMax;
            }
            if ($field->unit !== null) {
                $args[] = 'unit: '.var_export($field->unit, true);
            }
            $lines[] = $indent.'Field::integer('.implode(', ', $args).')';
        } else {
            $args = [
                'id: '.var_export($field->id, true),
                'column: '.var_export((string) $field->column, true),
            ];
            if ($field->max !== null) {
                $args[] = 'max: '.$field->max;
            }
            $lines[] = $indent.'Field::text('.implode(', ', $args).')';
        }

        $chainIndent = $indent.'    ';
        $lines[] = $chainIndent.'->label('.var_export($field->label, true).')';
        if ($field->requiredOnCreate) {
            $lines[] = $chainIndent.'->requiredOnCreate()';
        }
        if ($field->nullableDuringTransition) {
            $lines[] = $chainIndent.'->nullableDuringTransition()';
        } elseif (! $field->nullable) {
            $lines[] = $chainIndent.'->notNull()';
        } else {
            $lines[] = $chainIndent.'->nullable()';
        }
        if ($field->exposeAs !== null) {
            $lines[] = $chainIndent.'->exposeAs('.var_export($field->exposeAs, true).')';
        } else {
            $lines[] = $chainIndent.'->hidden()';
        }
        if ($field->checkName !== null && $field->checkExpression !== null) {
            $lines[] = $chainIndent.'->check('.var_export($field->checkName, true).', '.var_export($field->checkExpression, true).')';
        }
        $lines[] = $chainIndent."->sinceVersion({$field->sinceVersion})";

        return implode("\n", $lines);
    }

    /**
     * @return list<array{id: int|null, text: string, offset: int}>
     */
    private function tokenizeWithOffsets(string $source): array
    {
        $raw = token_get_all($source);
        $out = [];
        $offset = 0;
        foreach ($raw as $tok) {
            if (is_array($tok)) {
                $out[] = ['id' => $tok[0], 'text' => $tok[1], 'offset' => $offset];
                $offset += strlen($tok[1]);
            } else {
                $out[] = ['id' => null, 'text' => $tok, 'offset' => $offset];
                $offset += strlen($tok);
            }
        }

        return $out;
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return list<array{start: int, end: int, replacement: string}>
     */
    private function planDescribeVersionEdits(array $tokens, int $nextVersion): array
    {
        $edits = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            if ($tokens[$i]['id'] !== T_FUNCTION) {
                continue;
            }
            $nameIdx = $this->nextSignificant($tokens, $i + 1);
            if ($nameIdx === null || $tokens[$nameIdx]['text'] !== 'describe') {
                continue;
            }

            // Update default parameter `int $version = X`
            $j = $nameIdx + 1;
            while ($j < $count && $tokens[$j]['text'] !== '{') {
                if ($tokens[$j]['id'] === T_VARIABLE && $tokens[$j]['text'] === '$version') {
                    $eq = $this->nextSignificant($tokens, $j + 1);
                    if ($eq !== null && $tokens[$eq]['text'] === '=') {
                        $val = $this->nextSignificant($tokens, $eq + 1);
                        if ($val !== null && $tokens[$val]['id'] === T_LNUMBER) {
                            $edits[] = [
                                'start' => $tokens[$val]['offset'],
                                'end' => $tokens[$val]['offset'] + strlen($tokens[$val]['text']),
                                'replacement' => (string) $nextVersion,
                            ];
                        }
                    }
                }
                ++$j;
            }

            // Update `in_array($version, [1, ...], true)` inside describe()
            while ($j < $count) {
                if ($tokens[$j]['id'] === T_STRING && $tokens[$j]['text'] === 'in_array') {
                    $openParen = $this->nextSignificant($tokens, $j + 1);
                    $varIdx = $openParen !== null ? $this->nextSignificant($tokens, $openParen + 1) : null;
                    if ($varIdx !== null && $tokens[$varIdx]['text'] === '$version') {
                        $k = $varIdx + 1;
                        while ($k < $count && $tokens[$k]['text'] !== '[') {
                            ++$k;
                        }
                        if ($k < $count) {
                            $openBr = $k;
                            $closeBr = $openBr + 1;
                            $versions = [];
                            while ($closeBr < $count && $tokens[$closeBr]['text'] !== ']') {
                                if ($tokens[$closeBr]['id'] === T_LNUMBER) {
                                    $versions[] = (int) $tokens[$closeBr]['text'];
                                }
                                ++$closeBr;
                            }
                            if ($closeBr < $count && ! in_array($nextVersion, $versions, true)) {
                                $versions[] = $nextVersion;
                                sort($versions, SORT_NUMERIC);
                                $edits[] = [
                                    'start' => $tokens[$openBr]['offset'],
                                    'end' => $tokens[$closeBr]['offset'] + 1,
                                    'replacement' => '['.implode(', ', $versions).']',
                                ];
                            }
                        }
                    }
                    break;
                }
                ++$j;
            }

            break;
        }

        return $edits;
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return array{openIdx: int, closeIdx: int, openOffset: int, closeOffset: int}
     */
    private function findFieldsArrayBounds(array $tokens): array
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if ($tokens[$i]['id'] !== T_VARIABLE || $tokens[$i]['text'] !== '$fields') {
                continue;
            }
            $eq = $this->nextSignificant($tokens, $i + 1);
            if ($eq === null || $tokens[$eq]['text'] !== '=') {
                continue;
            }
            $open = $this->nextSignificant($tokens, $eq + 1);
            if ($open === null || $tokens[$open]['text'] !== '[') {
                continue;
            }
            $depth = 0;
            for ($j = $open; $j < $count; ++$j) {
                if ($tokens[$j]['text'] === '[') {
                    ++$depth;
                } elseif ($tokens[$j]['text'] === ']') {
                    --$depth;
                    if ($depth === 0) {
                        return [
                            'openIdx' => $open,
                            'closeIdx' => $j,
                            'openOffset' => $tokens[$open]['offset'],
                            'closeOffset' => $tokens[$j]['offset'],
                        ];
                    }
                }
            }
        }

        throw new SchemaCompileException('source_fields_array_not_found', 'Unable to locate $fields = [...] array in base PHP source.');
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return ?array{startIdx: int, endIdx: int}
     */
    private function findFieldItemTokens(array $tokens, string $fieldId): ?array
    {
        $bounds = $this->findFieldsArrayBounds($tokens);
        $items = [];
        $itemStart = $bounds['openIdx'] + 1;
        $depth = 0;

        for ($i = $bounds['openIdx'] + 1; $i < $bounds['closeIdx']; ++$i) {
            $t = $tokens[$i]['text'];
            if ($t === '(' || $t === '[' || $t === '{') {
                ++$depth;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                --$depth;
            } elseif ($t === ',' && $depth === 0) {
                $items[] = ['startIdx' => $itemStart, 'endIdx' => $i - 1];
                $itemStart = $i + 1;
            }
        }
        if ($itemStart < $bounds['closeIdx']) {
            $items[] = ['startIdx' => $itemStart, 'endIdx' => $bounds['closeIdx'] - 1];
        }

        foreach ($items as $span) {
            for ($i = $span['startIdx']; $i <= $span['endIdx']; ++$i) {
                if ($tokens[$i]['id'] === T_STRING && $tokens[$i]['text'] === 'id') {
                    $colon = $this->nextSignificant($tokens, $i + 1);
                    if ($colon !== null && $colon <= $span['endIdx'] && $tokens[$colon]['text'] === ':') {
                        $val = $this->nextSignificant($tokens, $colon + 1);
                        if ($val !== null && $val <= $span['endIdx'] && $tokens[$val]['id'] === T_CONSTANT_ENCAPSED_STRING) {
                            if ($this->decodePhpStringLiteral($tokens[$val]['text']) === $fieldId) {
                                return $span;
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  list<array{id: int|null, text: string, offset: int}>  $tokens
     * @return ?array{arrowStartOffset: int, nameStartOffset: int, argsStartOffset: int, argsEndOffset: int, closeParenEndOffset: int}
     */
    private function findChainedMethodCall(array $tokens, int $startIdx, int $endIdx, string $methodName): ?array
    {
        for ($i = $startIdx; $i <= $endIdx; ++$i) {
            if ($tokens[$i]['id'] !== T_OBJECT_OPERATOR) {
                continue;
            }
            $nameIdx = $this->nextSignificant($tokens, $i + 1);
            if ($nameIdx === null || $nameIdx > $endIdx || $tokens[$nameIdx]['id'] !== T_STRING || $tokens[$nameIdx]['text'] !== $methodName) {
                continue;
            }
            $openParen = $this->nextSignificant($tokens, $nameIdx + 1);
            if ($openParen === null || $openParen > $endIdx || $tokens[$openParen]['text'] !== '(') {
                continue;
            }
            $depth = 0;
            for ($j = $openParen; $j <= $endIdx; ++$j) {
                if ($tokens[$j]['text'] === '(') {
                    ++$depth;
                } elseif ($tokens[$j]['text'] === ')') {
                    --$depth;
                    if ($depth === 0) {
                        return [
                            'arrowStartOffset' => $tokens[$i]['offset'],
                            'nameStartOffset' => $tokens[$nameIdx]['offset'],
                            'argsStartOffset' => $tokens[$openParen]['offset'] + 1,
                            'argsEndOffset' => $tokens[$j]['offset'],
                            'closeParenEndOffset' => $tokens[$j]['offset'] + 1,
                        ];
                    }
                }
            }
        }

        return null;
    }

    /** @param list<array{id: int|null, text: string, offset: int}> $tokens */
    private function nextSignificant(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from; $i < $count; ++$i) {
            if ($tokens[$i]['id'] === T_WHITESPACE || $tokens[$i]['id'] === T_COMMENT || $tokens[$i]['id'] === T_DOC_COMMENT) {
                continue;
            }

            return $i;
        }

        return null;
    }

    private function decodePhpStringLiteral(string $literal): string
    {
        if (strlen($literal) < 2) {
            return $literal;
        }
        $quote = $literal[0];
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }

        return stripcslashes($inner);
    }

    private function lineStartOffset(string $source, int $offset): int
    {
        $pos = strrpos(substr($source, 0, $offset), "\n");

        return $pos === false ? 0 : $pos + 1;
    }

    /**
     * @param  list<array{start: int, end: int, replacement: string}>  $edits
     */
    private function applyByteEdits(string $source, array $edits): string
    {
        usort($edits, static fn (array $a, array $b): int => $b['start'] <=> $a['start']);
        foreach ($edits as $edit) {
            $source = substr($source, 0, $edit['start']).$edit['replacement'].substr($source, $edit['end']);
        }

        return $source;
    }

    /**
     * Generates a valid standard unified diff (compatible with `git apply --check`) with 3 lines of context.
     */
    public static function buildUnifiedDiff(string $relativePath, string $before, string $after, int $context = 3): string
    {
        $oldLines = self::splitLines($before);
        $newLines = self::splitLines($after);

        if ($oldLines === $newLines) {
            return '';
        }

        $ops = self::diffLinesLcs($oldLines, $newLines);
        $total = count($ops);

        // Identify indices of changed ops
        $changedIndices = [];
        for ($i = 0; $i < $total; ++$i) {
            if ($ops[$i]['type'] !== ' ') {
                $changedIndices[] = $i;
            }
        }
        if ($changedIndices === []) {
            return '';
        }

        // Merge into contiguous hunk windows with $context lines around changes
        $windows = [];
        foreach ($changedIndices as $idx) {
            $start = max(0, $idx - $context);
            $end = min($total - 1, $idx + $context);
            if ($windows !== [] && $start <= $windows[count($windows) - 1]['end'] + 1) {
                $windows[count($windows) - 1]['end'] = max($windows[count($windows) - 1]['end'], $end);
            } else {
                $windows[] = ['start' => $start, 'end' => $end];
            }
        }

        $out = [
            "--- a/{$relativePath}",
            "+++ b/{$relativePath}",
        ];

        foreach ($windows as $win) {
            $oldStart = null;
            $newStart = null;
            $oldCount = 0;
            $newCount = 0;
            $body = [];

            for ($i = $win['start']; $i <= $win['end']; ++$i) {
                $op = $ops[$i];
                if ($op['type'] === ' ') {
                    if ($oldStart === null) {
                        $oldStart = $op['oldLine'];
                    }
                    if ($newStart === null) {
                        $newStart = $op['newLine'];
                    }
                    ++$oldCount;
                    ++$newCount;
                    $body[] = ' '.$op['text'];
                } elseif ($op['type'] === '-') {
                    if ($oldStart === null) {
                        $oldStart = $op['oldLine'];
                    }
                    if ($newStart === null) {
                        $newStart = $op['newLine'];
                    }
                    ++$oldCount;
                    $body[] = '-'.$op['text'];
                } else {
                    if ($oldStart === null) {
                        $oldStart = $op['oldLine'];
                    }
                    if ($newStart === null) {
                        $newStart = $op['newLine'];
                    }
                    ++$newCount;
                    $body[] = '+'.$op['text'];
                }
            }

            $out[] = sprintf(
                '@@ -%d,%d +%d,%d @@',
                $oldStart ?? 1,
                $oldCount,
                $newStart ?? 1,
                $newCount,
            );
            foreach ($body as $line) {
                $out[] = $line;
            }
        }

        return implode("\n", $out)."\n";
    }

    /** @return list<string> */
    private static function splitLines(string $text): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        if (str_ends_with($normalized, "\n")) {
            $normalized = substr($normalized, 0, -1);
        }

        return $normalized === '' ? [] : explode("\n", $normalized);
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{type: string, text: string, oldLine: int, newLine: int}>
     */
    private static function diffLinesLcs(array $old, array $new): array
    {
        $n = count($old);
        $m = count($new);
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; --$i) {
            for ($j = $m - 1; $j >= 0; --$j) {
                if ($old[$i] === $new[$j]) {
                    $dp[$i][$j] = $dp[$i + 1][$j + 1] + 1;
                } else {
                    $dp[$i][$j] = $dp[$i + 1][$j] >= $dp[$i][$j + 1] ? $dp[$i + 1][$j] : $dp[$i][$j + 1];
                }
            }
        }

        $ops = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($old[$i] === $new[$j]) {
                $ops[] = ['type' => ' ', 'text' => $old[$i], 'oldLine' => $i + 1, 'newLine' => $j + 1];
                ++$i;
                ++$j;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $ops[] = ['type' => '-', 'text' => $old[$i], 'oldLine' => $i + 1, 'newLine' => $j + 1];
                ++$i;
            } else {
                $ops[] = ['type' => '+', 'text' => $new[$j], 'oldLine' => $i + 1, 'newLine' => $j + 1];
                ++$j;
            }
        }
        while ($i < $n) {
            $ops[] = ['type' => '-', 'text' => $old[$i], 'oldLine' => $i + 1, 'newLine' => $j + 1];
            ++$i;
        }
        while ($j < $m) {
            $ops[] = ['type' => '+', 'text' => $new[$j], 'oldLine' => $i + 1, 'newLine' => $j + 1];
            ++$j;
        }

        return $ops;
    }
}
