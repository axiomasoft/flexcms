<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Compiler;

use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;

/**
 * Imports a Filament studio-mode FormProposal into a verifiable PHP unified diff and updated TypeDefinition,
 * then runs the exact same off-web CompileType compiler used for Git PHP definitions and verifies that
 * AST-recompiling the patched PHP source reproduces the identical planDigest.
 */
final readonly class ProposalImporter
{
    private ProposalDiffBuilder $diffBuilder;

    private ProposalPhpAstVerifier $astVerifier;

    public function __construct(
        private CompileType $compiler = new CompileType,
    ) {
        $this->diffBuilder = new ProposalDiffBuilder;
        $this->astVerifier = new ProposalPhpAstVerifier($this->compiler);
    }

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
        string $sourceRelativePath = 'app/Blueprints/Type.php',
        ?string $expectedClassName = null,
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
            if ($baseType->fieldById($proposal->fieldId) instanceof Field) {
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

            $field = $nullableDuringTransition ? $field->nullableDuringTransition(true) : $field->notNull();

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
        } else {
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

        $unifiedDiff = null;
        if ($basePhpSource !== null) {
            $updatedPhpSource = $this->diffBuilder->transformPhpSource(
                source: $basePhpSource,
                proposal: $proposal,
                nextVersion: $nextVersion,
                addedField: $addedField,
                newLabel: $newLabel,
                newExposeAs: $newExposeAs,
            );

            $this->astVerifier->verifyRoundTripCompilation(
                patchedPhpSource: $updatedPhpSource,
                targetVersion: $nextVersion,
                previousLock: $previousLock,
                generatorVersion: $generatorVersion,
                selectedPrefix: $baseType->tablePrefix,
                existingPrefixOwners: $existingPrefixOwners,
                expectedPlanDigest: $compiled->planDigest,
                expectedClassName: $expectedClassName,
            );

            $unifiedDiff = ProposalDiffBuilder::buildUnifiedDiff($sourceRelativePath, $basePhpSource, $updatedPhpSource);
        }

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

    public static function buildUnifiedDiff(string $relativePath, string $before, string $after, int $context = 3): string
    {
        return ProposalDiffBuilder::buildUnifiedDiff($relativePath, $before, $after, $context);
    }
}
