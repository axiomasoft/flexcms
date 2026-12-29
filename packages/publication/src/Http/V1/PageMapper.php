<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Http\V1;

use FlexCMS\Publication\BlockApiProjectorRegistry;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Exceptions\PublicationException;
use stdClass;

/**
 * Pure v1 JSON mapper for C6 (`page.json`, `block.json`, `entities.json`).
 * - Projects only allowlisted public block & entity fields (never fileRef, execution_refs, subjectId, draft, etc.).
 * - Normalizes empty `entities` and empty `data` objects to stdClass (`{}` in JSON, never `[]`).
 * - Enforces referential closure: removes unreferenced/orphan entities and fails closed if any referenced key is missing.
 */
final class PageMapper
{
    /** @var list<string> */
    private const array FORBIDDEN_KEYS = [
        'execution_refs',
        'executionRefs',
        'subjectId',
        'customer_ref',
        'draft',
        'viewer',
        'fileRef',
        'internal',
        'authorId',
        'sourceDigest',
        'template',
        'viewPath',
    ];

    public function __construct(
        private readonly ?BlockApiProjectorRegistry $projectorRegistry = null,
    ) {}

    /**
     * @return array{
     *     pageId: string,
     *     revision: string,
     *     releaseNo: int,
     *     releaseLabel: string,
     *     generation: string,
     *     canonical: string,
     *     blocks: list<array<string, mixed>>,
     *     entities: stdClass|array<string, array<string, mixed>>
     * }
     */
    public function map(PageView $page): array
    {
        if ($page->status !== 200) {
            throw new PublicationException('invalid_page_state', $page->status !== 0 ? $page->status : 500, 'Cannot map non-200 PageView to v1 JSON.');
        }

        $safeFallbackHref = $this->sanitizeFallbackHref($page->canonicalPath !== '' ? $page->canonicalPath : '/');
        $closedLookup = array_fill_keys($page->closedFields, true);

        $blocks = [];
        $usedRefs = [];

        foreach ($page->blocks as $rawBlock) {
            $instance = (string) ($rawBlock['instance'] ?? '');
            $type = (string) ($rawBlock['type'] ?? '');
            $schemaVersion = max(1, (int) ($rawBlock['schemaVersion'] ?? 1));
            $variant = (string) ($rawBlock['variant'] ?? 'default');
            if ($variant === '') {
                $variant = 'default';
            }
            $status = (string) ($rawBlock['status'] ?? 'ok');
            $rawData = is_array($rawBlock['data'] ?? null) ? $rawBlock['data'] : [];
            $fallbackHref = $this->sanitizeFallbackHref((string) ($rawBlock['fallbackHref'] ?? $safeFallbackHref));

            if ($status !== 'ok' || ($rawBlock['fallbackActive'] ?? false) === true) {
                $unavailableData = ['refs' => []];
                if (isset($rawData['limit']) && is_int($rawData['limit']) && $rawData['limit'] >= 1) {
                    $unavailableData = ['limit' => $rawData['limit'], 'refs' => []];
                }

                $blocks[] = [
                    'instance' => $instance,
                    'type' => $type,
                    'schemaVersion' => $schemaVersion,
                    'variant' => $variant,
                    'status' => 'unavailable',
                    'data' => $unavailableData,
                    'fallback' => [
                        'variant' => 'default',
                        'href' => $fallbackHref,
                    ],
                ];

                continue;
            }

            if ($type === 'core.text-media') {
                $data = [
                    'heading' => (string) ($rawData['heading'] ?? ''),
                    'text' => (string) ($rawData['text'] ?? ''),
                ];
                if (is_array($rawData['image'] ?? null)) {
                    $img = $rawData['image'];
                    $src = (string) ($img['src'] ?? '');
                    $width = (int) ($img['width'] ?? 0);
                    $height = (int) ($img['height'] ?? 0);
                    if ($src !== '' && $width >= 1 && $height >= 1) {
                        $data['image'] = [
                            'src' => $src,
                            'alt' => (string) ($img['alt'] ?? ''),
                            'width' => $width,
                            'height' => $height,
                        ];
                    }
                }

                $blocks[] = [
                    'instance' => $instance,
                    'type' => $type,
                    'schemaVersion' => $schemaVersion,
                    'variant' => $variant,
                    'status' => 'ok',
                    'data' => $data,
                ];

                continue;
            }

            $registry = $this->projectorRegistry;
            if (! $registry instanceof BlockApiProjectorRegistry && function_exists('app') && app()->bound(BlockApiProjectorRegistry::class)) {
                $registry = app(BlockApiProjectorRegistry::class);
            }
            $projector = $registry?->forBlock($type);
            if ($projector !== null) {
                $blocks[] = $projector->projectBlock($rawBlock, $fallbackHref, $usedRefs);

                continue;
            }

            // Generic block: strip any forbidden keys, normalize empty map to stdClass.
            $cleanData = $this->stripForbiddenRecursive(self::stringKeyedArray($rawData));
            $blockEntry = [
                'instance' => $instance,
                'type' => $type,
                'schemaVersion' => $schemaVersion,
                'variant' => $variant,
                'status' => 'ok',
                'data' => $cleanData === [] ? new stdClass : $cleanData,
            ];
            if ($fallbackHref !== '') {
                $blockEntry['fallback'] = ['href' => $fallbackHref];
            }
            $blocks[] = $blockEntry;
        }

        // Build closed entity map strictly from referenced keys, enforcing allowlists & stripping closed/forbidden keys.
        $entities = [];
        foreach (array_keys($usedRefs) as $ref) {
            if (! isset($page->entities[$ref])) {
                throw new PublicationException('unresolved_reference', 503, "Referenced entity '{$ref}' is missing.");
            }
            $rawEntity = $page->entities[$ref];
            $cleanEntity = $this->projectEntity($ref, $rawEntity, $closedLookup);
            $entities[$ref] = $cleanEntity;
        }

        return [
            'pageId' => $page->nodeId ?? '',
            'revision' => $page->revisionLabel !== null && $page->revisionLabel !== ''
                ? $page->revisionLabel
                : ('r'.($page->revision ?? 1)),
            'releaseNo' => $page->releaseNo ?? 1,
            'releaseLabel' => $page->releaseLabel ?? ('r'.($page->releaseNo ?? 1)),
            'generation' => $page->generationLabel !== null && $page->generationLabel !== ''
                ? $page->generationLabel
                : ('r'.($page->releaseNo ?? 1)),
            'canonical' => $page->canonical,
            'blocks' => $blocks,
            'entities' => $entities === [] ? new stdClass : $entities,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, bool>  $closedLookup
     * @return array<string, mixed>
     */
    private function projectEntity(string $ref, array $raw, array $closedLookup): array
    {
        $registry = $this->projectorRegistry;
        if (! $registry instanceof BlockApiProjectorRegistry && function_exists('app') && app()->bound(BlockApiProjectorRegistry::class)) {
            $registry = app(BlockApiProjectorRegistry::class);
        }
        $projector = $registry?->forEntityRef($ref);
        if ($projector !== null) {
            return $projector->projectEntity($ref, $raw, $closedLookup);
        }

        return $this->stripForbiddenRecursive($raw, $closedLookup);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, bool>  $closedLookup
     * @return array<string, mixed>
     */
    private function stripForbiddenRecursive(array $data, array $closedLookup = []): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (isset($closedLookup[$k]) || in_array($k, self::FORBIDDEN_KEYS, true)) {
                continue;
            }
            $out[$k] = is_array($v) && ! array_is_list($v)
                ? $this->stripForbiddenRecursive(self::stringKeyedArray($v), $closedLookup)
                : $v;
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    private function sanitizeFallbackHref(string $href): string
    {
        if (preg_match('/^\/(?!\/)[^?#\s\\\\]*$/', $href) === 1) {
            return $href;
        }

        return '/';
    }
}
