<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Http\V1;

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

    /** @var list<string> */
    private const array POINT_ALLOWED_FIELDS = ['id', 'title', 'address', 'district'];

    /**
     * @return array{
     *     pageId: string,
     *     revision: string,
     *     generation: string,
     *     canonical: string,
     *     blocks: list<array<string, mixed>>,
     *     entities: stdClass|array<string, array<string, mixed>>
     * }
     */
    public function map(PageView $page): array
    {
        if ($page->status !== 200) {
            throw new PublicationException('invalid_page_state', $page->status ?: 500, 'Cannot map non-200 PageView to v1 JSON.');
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

            if ($type === 'studio.pickup-points' || $type === 'store.offer-grid') {
                $prefix = $type === 'store.offer-grid' ? 'offer' : 'point';
                $refs = [];
                foreach (($rawData['refs'] ?? []) as $ref) {
                    if (is_string($ref) && preg_match('/^'.$prefix.':[^,\s\/]+$/', $ref) === 1) {
                        $refs[] = $ref;
                        $usedRefs[$ref] = true;
                    }
                }

                $blocks[] = [
                    'instance' => $instance,
                    'type' => $type,
                    'schemaVersion' => $schemaVersion,
                    'variant' => $variant,
                    'status' => 'ok',
                    'data' => [
                        'limit' => max(1, (int) ($rawData['limit'] ?? 1)),
                        'refs' => $refs,
                    ],
                    'fallback' => [
                        'variant' => 'default',
                        'href' => $fallbackHref,
                    ],
                ];

                continue;
            }

            // Generic block: strip any forbidden keys, normalize empty map to stdClass.
            $cleanData = $this->stripForbiddenRecursive($rawData);
            $blockEntry = [
                'instance' => $instance,
                'type' => $type,
                'schemaVersion' => $schemaVersion,
                'variant' => $variant,
                'status' => 'ok',
                'data' => $cleanData === [] ? new stdClass() : $cleanData,
            ];
            if ($fallbackHref !== '') {
                $blockEntry['fallback'] = ['href' => $fallbackHref];
            }
            $blocks[] = $blockEntry;
        }

        // Build closed entity map strictly from referenced keys, enforcing allowlists & stripping closed/forbidden keys.
        $entities = [];
        foreach (array_keys($usedRefs) as $ref) {
            if (!isset($page->entities[$ref]) || !is_array($page->entities[$ref])) {
                throw new PublicationException('unresolved_reference', 503, "Referenced entity '{$ref}' is missing.");
            }
            $rawEntity = $page->entities[$ref];
            $cleanEntity = $this->projectEntity($ref, $rawEntity, $closedLookup);
            $entities[$ref] = $cleanEntity;
        }

        return [
            'pageId' => (string) ($page->nodeId ?? ''),
            'revision' => $page->revisionLabel !== null && $page->revisionLabel !== ''
                ? $page->revisionLabel
                : ('r'.(int) ($page->revision ?? 1)),
            'generation' => $page->generationLabel !== null && $page->generationLabel !== ''
                ? $page->generationLabel
                : ('g'.(int) ($page->generation ?? 1)),
            'canonical' => $page->canonical,
            'blocks' => $blocks,
            'entities' => $entities === [] ? new stdClass() : $entities,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, bool> $closedLookup
     * @return array<string, mixed>
     */
    private function projectEntity(string $ref, array $raw, array $closedLookup): array
    {
        if (str_starts_with($ref, 'offer:')) {
            return [
                'variantId' => $raw['variantId'], 'title' => $raw['title'],
                'price' => ['minor' => $raw['price']['minor'], 'currency' => $raw['price']['currency']],
                'available' => $raw['available'],
            ];
        }

        if (str_starts_with($ref, 'point:')) {
            $out = [];
            foreach (self::POINT_ALLOWED_FIELDS as $field) {
                if (isset($closedLookup[$field]) || !array_key_exists($field, $raw) || $raw[$field] === null) {
                    continue;
                }
                $val = (string) $raw[$field];
                if ($val !== '') {
                    $out[$field] = $val;
                }
            }
            if (!isset($out['id'], $out['title'], $out['address']) || 'point:'.$out['id'] !== $ref) {
                throw new PublicationException('invalid_entity', 503, "Entity '{$ref}' is missing required public fields.");
            }

            return $out;
        }

        return $this->stripForbiddenRecursive($raw, $closedLookup);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, bool> $closedLookup
     * @return array<string, mixed>
     */
    private function stripForbiddenRecursive(array $data, array $closedLookup = []): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $key = (string) $k;
            if (isset($closedLookup[$key]) || in_array($key, self::FORBIDDEN_KEYS, true)) {
                continue;
            }
            $out[$key] = is_array($v) && !array_is_list($v)
                ? $this->stripForbiddenRecursive($v, $closedLookup)
                : $v;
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
