<?php

declare(strict_types=1);

namespace Flex\Publication\Queries;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Editing\ResolveField;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\BlockSnapshotRegistry;
use Flex\Publication\Contracts\BlockSnapshotProvider;
use Flex\Publication\Contracts\ExtensionGate;
use Flex\Publication\Contracts\FieldPolicy;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Render\Data\BlockRegistry;

/**
 * Walks visible page placements in document order, evaluates ExtensionGate
 * fallbacks before data planning, resolves layered block field values, and
 * prepares batched reference collection inputs (zero N+1 SQL).
 */
final readonly class PageBlockHydrator
{
    public function __construct(
        private DocumentRepository $documentRows,
        private ResolveField $resolveField = new ResolveField,
        private ?ExtensionGate $extensionGate = null,
        private ?FieldPolicy $fieldPolicy = null,
        private EffectiveValuesResolver $effectiveValues = new EffectiveValuesResolver,
    ) {}

    /**
     * Loads and resolves all pinned section documents for a locale.
     *
     * @return array<string, array{values: array<string, mixed>, ancestors: list<string>}>
     */
    public function loadPinnedResolvedSections(ExecutionContext $scope, Manifest $manifest, string $locale): array
    {
        $sectionIds = array_fill_keys($this->documentRows->sectionIds($scope), true);
        $rawSections = [];
        foreach ($manifest->documents as $nodeId => $locales) {
            if (! isset($locales[$locale]) || ! isset($sectionIds[$nodeId])) {
                continue;
            }
            $rev = $this->documentRows->read(
                $scope,
                new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $locales[$locale]),
            );
            if ($rev->body instanceof SectionBody) {
                $rawSections[$nodeId] = $rev->body->values;
            }
        }

        return EffectiveValuesResolver::resolveSectionsForLocale($rawSections);
    }

    /**
     * Plans ordered block entries, reference batch inputs, and active closed fields
     * for every visible placement in a page body.
     *
     * @param  array<string, array{values: array<string, mixed>, ancestors: list<string>}>  $resolvedSections
     * @param  array<string, array<string, mixed>>  $lockedByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaults
     * @return array{
     *     orderedEntries: list<array<string, mixed>>,
     *     referenceInputs: list<array<string, mixed>>,
     *     closedFields: list<string>
     * }
     */
    public function plan(
        ExecutionContext $scope,
        Principal $viewer,
        Manifest $manifest,
        PageBody $body,
        BlockRegistry $pinnedRegistry,
        array $resolvedSections,
        array $lockedByInstance,
        array $themeDefaults,
        ?BlockSnapshotRegistry $snapshotRegistry,
    ): array {
        $policyVersion = $this->fieldPolicy?->policyVersion($scope, $viewer) ?? 'v1';
        $orderedEntries = [];
        $referenceInputs = [];
        $closedFieldsMap = [];

        foreach ($body->slots as $slotName => $slot) {
            foreach ($this->flattenPlacements($slot->placements, $pinnedRegistry) as $placement) {
                $shared = ($placement->preset !== null && isset($resolvedSections[$placement->preset]))
                    ? $resolvedSections[$placement->preset]['values']
                    : [];
                $locked = $lockedByInstance[$placement->instance] ?? [];
                $theme = $themeDefaults[$placement->type] ?? [];

                $fallback = $this->evaluateExtensionFallback($scope, $manifest, $placement);
                $isRequired = (bool) ($placement->origin['required'] ?? false);

                if ($fallback['active']) {
                    if ($isRequired) {
                        throw new PublicationException('retry_later', 503, "Required extension block '{$placement->instance}' is disabled.");
                    }
                    $orderedEntries[] = [
                        'kind' => 'fallback',
                        'slot' => $slotName,
                        'placement' => $placement,
                        'fallbackPackage' => $fallback['package'],
                        'fallbackVariant' => $fallback['variant'],
                    ];

                    continue;
                }

                $snapshotProvider = $snapshotRegistry?->forBlock($placement->type);
                if ($snapshotProvider instanceof BlockSnapshotProvider && ! $snapshotProvider->isLive($placement->type)) {
                    $limitRes = $this->effectiveValues->resolveField(
                        resolveField: $this->resolveField,
                        blockType: $placement->type,
                        field: 'limit',
                        localOverrides: $placement->overrides,
                        sharedValues: $shared,
                        lockedValues: $locked,
                        themeDefaults: $theme,
                        accepts: static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12,
                    );
                    $effectiveLimit = (int) ($limitRes['value'] ?? 6);
                    $closedFields = $this->fieldPolicy?->closedFields($scope, $viewer, $placement->type) ?? [];
                    foreach ($closedFields as $cf) {
                        $closedFieldsMap[$cf] = true;
                    }
                    $planned = $snapshotProvider->planReference($scope, $viewer, $placement, [
                        'slot' => $slotName,
                        'limit' => $effectiveLimit,
                        'limitSource' => $limitRes['source'] ?? 'schema',
                        'required' => $isRequired,
                        'policyVersion' => $policyVersion,
                        'closedFields' => $closedFields,
                        'manifest' => $manifest,
                    ]);
                    if ($planned !== null) {
                        $referenceInputs[] = $planned['referenceInput'];
                        $orderedEntries[] = $planned['entryMeta'] + [
                            'kind' => 'collection',
                            'slot' => $slotName,
                            'placement' => $placement,
                            'limit' => $effectiveLimit,
                            'limitSource' => $limitRes['source'] ?? 'schema',
                            'required' => $isRequired,
                        ];

                        continue;
                    }
                }

                $formData = null;
                if ($placement->type === 'forms.contact') {
                    $heading = $this->effectiveValues->resolveField(
                        $this->resolveField,
                        $placement->type,
                        'heading',
                        $placement->overrides,
                        $shared,
                        $locked,
                        $theme,
                    );
                    $formData = ['heading' => $heading['present'] ? $heading['value'] : null];
                }

                $kind = in_array($placement->type, ['core.text-media', 'core.image'], true) ? 'image-block' : 'generic';

                $orderedEntries[] = [
                    'kind' => $kind,
                    'slot' => $slotName,
                    'placement' => $placement,
                    'required' => $isRequired,
                    'formData' => $formData,
                    'resolvedData' => $kind === 'generic'
                        ? $this->resolveRegisteredBlockData($placement, $pinnedRegistry, $shared, $locked, $theme)
                        : null,
                ];
            }
        }

        $closedFieldsList = array_keys($closedFieldsMap);
        sort($closedFieldsList, SORT_STRING);

        return [
            'orderedEntries' => $orderedEntries,
            'referenceInputs' => $referenceInputs,
            'closedFields' => $closedFieldsList,
        ];
    }

    /**
     * Unfolds decorative wrapper nodes in document order while keeping regular placements intact.
     *
     * @param  list<Placement>  $placements
     * @return list<Placement>
     */
    private function flattenPlacements(array $placements, BlockRegistry $registry): array
    {
        $out = [];
        foreach ($placements as $placement) {
            $spec = $registry->blocks[$placement->type] ?? null;
            $isDecorative = $spec !== null && (($spec->publicData['decorative'] ?? false) === true);
            if ($isDecorative && $placement->slots !== []) {
                foreach ($placement->slots as $childSlot) {
                    foreach ($this->flattenPlacements($childSlot->placements, $registry) as $child) {
                        $out[] = $child;
                    }
                }

                continue;
            }
            $out[] = $placement;
        }

        return $out;
    }

    /**
     * Resolves all fields declared by a registered block through the canonical layer ladder.
     * Missing fields remain absent so required-field failures are not hidden by a fallback value.
     *
     * @param  array<string, mixed>  $shared
     * @param  array<string, mixed>  $locked
     * @param  array<string, mixed>  $theme
     * @return array<string, mixed>|null
     */
    private function resolveRegisteredBlockData(
        Placement $placement,
        BlockRegistry $registry,
        array $shared,
        array $locked,
        array $theme,
    ): ?array {
        $spec = $registry->blocks[$placement->type] ?? null;
        if ($spec === null) {
            return null;
        }

        $schemaDefaults = [];
        foreach ($spec->fields as $field => $definition) {
            if (array_key_exists('default', $definition)) {
                $schemaDefaults[$field] = $definition['default'];
            }
        }

        $resolved = [];
        foreach (array_keys($spec->fields) as $field) {
            $result = $this->effectiveValues->resolveField(
                resolveField: $this->resolveField,
                blockType: $placement->type,
                field: $field,
                localOverrides: $placement->overrides,
                sharedValues: $shared,
                lockedValues: $locked,
                themeDefaults: $theme,
                schemaDefaults: $schemaDefaults,
            );
            if ($result['present']) {
                $resolved[$field] = $result['value'];
            }
        }

        return $resolved;
    }

    /**
     * @return array{active: bool, package: ?string, variant: string}
     */
    private function evaluateExtensionFallback(ExecutionContext $scope, Manifest $manifest, Placement $placement): array
    {
        foreach ($manifest->activeExtensions as $ext) {
            if (($ext['blockType'] ?? null) === $placement->type && is_string($ext['package'] ?? null)) {
                $pkg = $ext['package'];
                if (isset($manifest->fallbackPackages[$pkg])) {
                    return [
                        'active' => true,
                        'package' => $pkg,
                        'variant' => $manifest->fallbackPackages[$pkg],
                    ];
                }
                if ($this->extensionGate instanceof ExtensionGate) {
                    $decision = $this->extensionGate->forRender($scope, $pkg, (int) ($ext['grantVersion'] ?? 1));
                    if (! $decision['allowed'] || $decision['fallback']) {
                        return [
                            'active' => true,
                            'package' => $pkg,
                            'variant' => 'host_fallback',
                        ];
                    }
                }
            }
        }

        return ['active' => false, 'package' => null, 'variant' => ''];
    }
}
