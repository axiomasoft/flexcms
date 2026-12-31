<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

use Flex\Content\Editing\FieldSchemaValidator;
use Flex\Content\Editing\ResolveField;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Data\BlockRegistry;

/**
 * Validates DraftDocument trees against compiled T08 BlockRegistry schemas,
 * slot allowlists, unique instance IDs, nesting/count limits, and section cycle rules.
 */
final class ValidateDocument
{
    public const int MAX_PLACEMENTS = 64;

    public const int MAX_DEPTH = 4;

    /**
     * @param  array<string, array<string, mixed>>  $extraBlockSchemas  Optional additional server-known block schemas
     * @param  array<string, array<string, mixed>>  $sharedSections  Optional map of preset => section values/refs for cycle/value checks
     */
    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly ResolveField $resolveField = new ResolveField,
        private readonly array $extraBlockSchemas = [],
        private readonly array $sharedSections = [],
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $sharedSectionsOverride
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     */
    public function handle(
        ExecutionContext $scope,
        Principal $viewer,
        DraftDocument $document,
        array $sharedSectionsOverride = [],
        array $lockedValuesByInstance = [],
        array $themeDefaultsByBlock = [],
    ): ValidatedDocument {
        if (! $document->key->scope->equals($scope)) {
            throw new ContentException('site_mismatch', 404, 'DraftDocument scope does not match ExecutionContext.');
        }

        $sections = $sharedSectionsOverride !== [] ? $sharedSectionsOverride : $this->sharedSections;
        $instanceIndex = [];

        if ($document->body instanceof PageBody) {
            $totalPlacements = 0;
            $this->validateSlots(
                slots: $document->body->slots,
                depth: 1,
                parentChain: [],
                allowedSlotsOverride: null,
                totalPlacements: $totalPlacements,
                instanceIndex: $instanceIndex,
                sections: $sections,
                lockedValuesByInstance: $lockedValuesByInstance,
                themeDefaultsByBlock: $themeDefaultsByBlock,
            );
        } elseif ($document->body instanceof SectionBody) {
            $this->validateSectionBody($document->key->nodeId, $document->body, $sections);
        } elseif ($document->body instanceof MenuBody) {
            $this->validateMenuBody($document->body);
        } elseif ($document->body instanceof GlobalBody) {
            $this->validateGlobalBody($document->body);
        }

        return new ValidatedDocument(
            document: $document,
            canonicalHash: $document->canonicalHash(),
            instanceIndex: $instanceIndex,
        );
    }

    /** @var array<string, array<string, mixed>> */
    private array $descriptorCache = [];

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $sectionFieldsCache = null;

    /**
     * @return array<string, mixed>
     */
    public function blockSchema(string $blockType): array
    {
        if (isset($this->extraBlockSchemas[$blockType])) {
            return $this->extraBlockSchemas[$blockType];
        }
        if (isset($this->descriptorCache[$blockType])) {
            return $this->descriptorCache[$blockType];
        }
        if (isset($this->registry->blocks[$blockType])) {
            return $this->descriptorCache[$blockType] = $this->registry->blocks[$blockType]->toEditorDescriptor();
        }

        throw new ContentException(
            'unknown_block',
            422,
            "Unknown block type '{$blockType}'.",
            [['field' => $blockType, 'code' => 'unknown_block']],
        );
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  list<string>  $parentChain
     * @param  ?list<string>  $allowedSlotsOverride
     * @param  array<string, array{slot: string, instanceChain: list<string>, placement: Placement}>  $instanceIndex
     * @param  array<string, array<string, mixed>>  $sections
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     */
    private function validateSlots(
        array $slots,
        int $depth,
        array $parentChain,
        ?array $allowedSlotsOverride,
        int &$totalPlacements,
        array &$instanceIndex,
        array $sections,
        array $lockedValuesByInstance,
        array $themeDefaultsByBlock,
    ): void {
        if ($depth > self::MAX_DEPTH) {
            throw new ContentException(
                'max_depth_exceeded',
                422,
                'Document nesting depth exceeds limit of '.self::MAX_DEPTH.'.',
            );
        }

        foreach ($slots as $slotName => $slot) {
            if ($allowedSlotsOverride !== null && ! in_array($slotName, $allowedSlotsOverride, true)) {
                throw new ContentException(
                    'forbidden_slot',
                    422,
                    "Slot '{$slotName}' is not declared on parent block.",
                    [['field' => $slotName, 'code' => 'forbidden_slot']],
                );
            }

            foreach ($slot->placements as $placement) {
                $totalPlacements++;
                if ($totalPlacements > self::MAX_PLACEMENTS) {
                    throw new ContentException(
                        'too_many_placements',
                        422,
                        'Document exceeds maximum of '.self::MAX_PLACEMENTS.' placements.',
                    );
                }

                if (isset($instanceIndex[$placement->instance])) {
                    throw new ContentException(
                        'duplicate_instance',
                        422,
                        "Duplicate placement instance '{$placement->instance}'.",
                        [['field' => $placement->instance, 'code' => 'duplicate_instance']],
                    );
                }

                $schema = $this->blockSchema($placement->type);
                if ($placement->schemaVersion !== (int) ($schema['schemaVersion'] ?? 1)) {
                    throw new ContentException(
                        'schema_version_mismatch',
                        422,
                        "Block '{$placement->type}' expects schemaVersion {$schema['schemaVersion']}, got {$placement->schemaVersion}.",
                    );
                }

                $allowedSlots = (array) ($schema['allowedSlots'] ?? ['main']);
                if (! in_array($slotName, $allowedSlots, true)) {
                    throw new ContentException(
                        'forbidden_slot',
                        422,
                        "Block '{$placement->type}' is not allowed in slot '{$slotName}'.",
                        [['field' => "{$placement->instance}.slot", 'code' => 'forbidden_slot']],
                    );
                }

                $allowedVariants = (array) ($schema['allowedVariants'] ?? ['default']);
                if ($placement->variant !== null && ! in_array($placement->variant, $allowedVariants, true)) {
                    throw new ContentException(
                        'unknown_variant',
                        422,
                        "Unknown variant '{$placement->variant}' for block '{$placement->type}'.",
                        [['field' => "{$placement->instance}.variant", 'code' => 'unknown_variant']],
                    );
                }

                if ($placement->preset !== null) {
                    $this->assertNoSectionCycle($placement->preset, $sections, [], []);
                }

                $fields = (array) ($schema['fields'] ?? []);
                foreach ($placement->overrides as $fieldId => $value) {
                    if (! array_key_exists($fieldId, $fields)) {
                        throw new ContentException(
                            'unknown_field',
                            422,
                            "Unknown field '{$fieldId}' on block '{$placement->type}'.",
                            [['field' => "{$placement->instance}.{$fieldId}", 'code' => 'unknown_field']],
                        );
                    }
                    $fieldSpec = (array) $fields[$fieldId];
                    if (! FieldSchemaValidator::accepts($fieldSpec, $value)) {
                        throw new ContentException(
                            'field_out_of_range',
                            422,
                            "field_out_of_range/local/{$fieldId}",
                            [['field' => "{$placement->instance}.{$fieldId}", 'code' => 'field_out_of_range']],
                        );
                    }
                }

                // Also validate effective resolution across layers for every schema field.
                $sharedValues = [];
                if ($placement->preset !== null && isset($sections[$placement->preset])) {
                    $sec = $sections[$placement->preset];
                    $sharedValues = is_array($sec['values'] ?? null) ? $sec['values'] : $sec;
                }
                $themeDefaults = $themeDefaultsByBlock[$placement->type] ?? [];
                $lockedValues = $lockedValuesByInstance[$placement->instance] ?? [];

                foreach ($fields as $fieldId => $fieldSpec) {
                    $fieldId = (string) $fieldId;
                    /** @var array<string, mixed> $fieldSpec */
                    $schemaDefault = array_key_exists('default', $fieldSpec) ? [$fieldId => $fieldSpec['default']] : [];
                    /** @var array<string, array<string, mixed>> $layers */
                    $layers = [
                        'locked' => $lockedValues,
                        'local' => $placement->overrides,
                        'shared' => $sharedValues,
                        'call' => [],
                        'theme' => $themeDefaults,
                        'schema' => $schemaDefault,
                    ];
                    $allowedLayers = is_array($fieldSpec['allowedLayers'] ?? null) ? $fieldSpec['allowedLayers'] : array_keys($layers);
                    $layers = array_intersect_key($layers, array_fill_keys($allowedLayers, true));
                    $resolved = $this->resolveField->handle(
                        $fieldId,
                        $layers,
                        static fn (mixed $v): bool => FieldSchemaValidator::accepts($fieldSpec, $v),
                    );
                    if (($fieldSpec['required'] ?? false) === true && ! $resolved['present']) {
                        throw new ContentException(
                            'required_field_missing',
                            422,
                            "Required field '{$fieldId}' missing on '{$placement->instance}'.",
                            [['field' => "{$placement->instance}.{$fieldId}", 'code' => 'required_field_missing']],
                        );
                    }
                }

                $chain = [...$parentChain, $placement->instance];
                $instanceIndex[$placement->instance] = [
                    'slot' => $slotName,
                    'instanceChain' => $chain,
                    'placement' => $placement,
                ];

                if ($placement->slots !== []) {
                    /** @var list<string> $nestedAllowed */
                    $nestedAllowed = array_values(array_map('strval', (array) ($schema['childSlots'] ?? [])));
                    if ($nestedAllowed === []) {
                        throw new ContentException(
                            'forbidden_slot',
                            422,
                            "Block '{$placement->type}' does not declare child slots.",
                        );
                    }
                    $this->validateSlots(
                        slots: $placement->slots,
                        depth: $depth + 1,
                        parentChain: $chain,
                        allowedSlotsOverride: $nestedAllowed,
                        totalPlacements: $totalPlacements,
                        instanceIndex: $instanceIndex,
                        sections: $sections,
                        lockedValuesByInstance: $lockedValuesByInstance,
                        themeDefaultsByBlock: $themeDefaultsByBlock,
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $sections
     */
    private function validateSectionBody(string $nodeId, SectionBody $body, array $sections): void
    {
        $merged = $sections;
        $merged[$nodeId] = ['values' => $body->values];
        $this->assertNoSectionCycle($nodeId, $merged, [], []);

        $allowedSectionFields = $this->collectAllowedSectionFields();

        foreach ($body->values as $fieldId => $value) {
            if ($fieldId === '') {
                throw new ContentException('unknown_field', 422, 'Section field name must be non-empty string.');
            }
            if ($fieldId === 'preset') {
                if (! is_string($value) || $value === '') {
                    throw new ContentException('invalid_preset', 422, 'Section preset link must be non-empty string.');
                }

                continue;
            }
            if (! array_key_exists($fieldId, $allowedSectionFields)) {
                throw new ContentException(
                    'unknown_field',
                    422,
                    "Unknown section field '{$fieldId}'.",
                    [['field' => $fieldId, 'code' => 'unknown_field']],
                );
            }
            $specs = $allowedSectionFields[$fieldId];
            $accepted = false;
            foreach ($specs as $fieldSpec) {
                if (FieldSchemaValidator::accepts($fieldSpec, $value)) {
                    $accepted = true;
                    break;
                }
            }
            if (! $accepted) {
                throw new ContentException(
                    'field_out_of_range',
                    422,
                    "field_out_of_range/shared/{$fieldId}",
                    [['field' => $fieldId, 'code' => 'field_out_of_range']],
                );
            }
        }
    }

    /**
     * Collects all field specifications from registered & extra block schemas that allow shared-section values.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function collectAllowedSectionFields(): array
    {
        if ($this->sectionFieldsCache !== null) {
            return $this->sectionFieldsCache;
        }

        $fields = [];
        $allSchemas = [];
        foreach ($this->registry->blocks as $blockType => $spec) {
            $allSchemas[] = $this->descriptorCache[$blockType] ??= $spec->toEditorDescriptor();
        }
        foreach ($this->extraBlockSchemas as $schema) {
            $allSchemas[] = $schema;
        }

        foreach ($allSchemas as $schema) {
            foreach ((array) ($schema['fields'] ?? []) as $fieldId => $fieldSpec) {
                if (! is_string($fieldId) || ! is_array($fieldSpec)) {
                    continue;
                }
                if (isset($fieldSpec['allowedLayers']) && is_array($fieldSpec['allowedLayers']) && ! in_array('shared', $fieldSpec['allowedLayers'], true)) {
                    continue;
                }
                /** @var array<string, mixed> $fieldSpec */
                $fields[$fieldId][] = $fieldSpec;
            }
        }

        return $this->sectionFieldsCache = $fields;
    }

    private function validateMenuBody(MenuBody $body): void
    {
        foreach ($body->items as $idx => $item) {
            $item->validateHref();
            if (FieldSchemaValidator::containsForbiddenCode($item->label)) {
                throw new ContentException(
                    'forbidden_code',
                    422,
                    "Forbidden code in menu item {$idx}.",
                );
            }
        }
    }

    private function validateGlobalBody(GlobalBody $body): void
    {
        if (count($body->values) > 128) {
            throw new ContentException('too_many_global_fields', 422, 'Global document exceeds maximum of 128 top-level keys.');
        }

        foreach ($body->values as $key => $value) {
            if (trim($key) === '' || preg_match('/\A[a-zA-Z_][a-zA-Z0-9_.-]{0,63}\z/', $key) !== 1) {
                throw new ContentException('invalid_global_key', 422, "Invalid global key '{$key}'.");
            }
            $this->validateGlobalValue($key, $value, 1);
        }
    }

    private function validateGlobalValue(string $path, mixed $value, int $depth): void
    {
        if ($depth > 5) {
            throw new ContentException('max_depth_exceeded', 422, "Global field '{$path}' exceeds maximum nesting depth.");
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return;
        }

        if (is_string($value)) {
            if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || strlen($value) > 20000) {
                throw new ContentException('invalid_global_value', 422, "Global field '{$path}' violates string constraints.");
            }
            if (FieldSchemaValidator::containsForbiddenCode($value)) {
                throw new ContentException('forbidden_code', 422, "Forbidden code in global field '{$path}'.");
            }

            return;
        }

        if (is_array($value)) {
            if (count($value) > 128) {
                throw new ContentException('invalid_global_value', 422, "Global field '{$path}' exceeds maximum array size.");
            }
            foreach ($value as $k => $item) {
                $this->validateGlobalValue($path.'.'.$k, $item, $depth + 1);
            }

            return;
        }

        throw new ContentException('invalid_global_value', 422, "Unsupported value type in global field '{$path}'.");
    }

    /**
     * Active-stack vs completed-set cycle detection per 01-document.md §4.
     * Reusing a shared section from sibling branches is valid; returning to an ancestor is a cycle.
     *
     * @param  array<string, array<string, mixed>>  $sections
     * @param  array<string, bool>  $activeStack
     * @param  array<string, bool>  $completed
     */
    private function assertNoSectionCycle(
        string $sectionId,
        array $sections,
        array $activeStack,
        array $completed,
    ): void {
        if (isset($activeStack[$sectionId])) {
            throw new ContentException(
                'section_cycle',
                422,
                "Cycle detected in shared section '{$sectionId}'.",
                [['field' => 'preset', 'code' => 'section_cycle']],
            );
        }
        if (isset($completed[$sectionId]) || ! isset($sections[$sectionId])) {
            return;
        }

        $activeStack[$sectionId] = true;
        $sec = $sections[$sectionId];
        $values = is_array($sec['values'] ?? null) ? $sec['values'] : $sec;
        if (isset($values['preset']) && is_string($values['preset'])) {
            $this->assertNoSectionCycle($values['preset'], $sections, $activeStack, $completed);
        }
        unset($activeStack[$sectionId]);
        $completed[$sectionId] = true;
    }
}
