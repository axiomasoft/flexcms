<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use Flex\Bundle\Exceptions\BundleException;
use Illuminate\Support\Str;

/**
 * Deterministic UUIDv7 remapper for SiteBundle v2 imports.
 * Guarantees every remapped ID is a fresh UUIDv7 strictly disjoint from its source ID.
 */
final class IdRemapper
{
    /** @var array<string, array<string, string>> namespace => oldId(lower) => newUuidV7 */
    private array $maps = [];

    /** @var array<string, array<string, true>> namespace => newUuidV7 => true */
    private array $issued = [];

    /** @var array<string, true> UUID-shaped handles that are NOT document IDs */
    private array $preservedHandles = [];

    public function preserveHandle(string $handle): void
    {
        $this->preservedHandles[$handle] = true;
    }

    public function map(string $namespace, string $oldId): string
    {
        $key = strtolower($oldId);
        if (isset($this->maps[$namespace][$key])) {
            return $this->maps[$namespace][$key];
        }

        do {
            $newId = (string) Str::uuid7();
        } while ($newId === $key || isset($this->issued[$namespace][$newId]));

        $this->maps[$namespace][$key] = $newId;
        $this->issued[$namespace][$newId] = true;

        return $newId;
    }

    public function registerExplicit(string $namespace, string $oldId, string $newId): void
    {
        $oldKey = strtolower($oldId);
        $newKey = strtolower($newId);
        if ($oldKey === $newKey) {
            throw new BundleException('id_remap_collision', 422, "Remapped ID in '{$namespace}' must differ from source ID '{$oldId}'.");
        }
        $existing = $this->maps[$namespace][$oldKey] ?? null;
        if ($existing !== null && $existing !== $newKey) {
            throw new BundleException('id_remap_conflict', 422, "Conflicting explicit remap for '{$namespace}:{$oldId}'.");
        }
        $this->maps[$namespace][$oldKey] = $newKey;
        $this->issued[$namespace][$newKey] = true;
    }

    public function lookup(string $namespace, string $oldId): ?string
    {
        return $this->maps[$namespace][strtolower($oldId)] ?? null;
    }

    public function has(string $namespace, string $oldId): bool
    {
        return isset($this->maps[$namespace][strtolower($oldId)]);
    }

    /** @return array<string, string> */
    public function all(string $namespace): array
    {
        return $this->maps[$namespace] ?? [];
    }

    /** @return array<string, array<string, string>> */
    public function toArray(): array
    {
        return $this->maps;
    }

    /** @param array<string, array<string, string>> $maps */
    public static function fromArray(array $maps): self
    {
        $remapper = new self;
        foreach ($maps as $namespace => $entries) {
            foreach ($entries as $oldId => $newId) {
                $remapper->registerExplicit($namespace, $oldId, $newId);
            }
        }

        return $remapper;
    }

    public function assertNoSourceCollisions(string $namespace): void
    {
        $map = $this->maps[$namespace] ?? [];
        $targets = array_fill_keys(array_values($map), true);
        foreach (array_keys($map) as $sourceId) {
            if (isset($targets[$sourceId])) {
                throw new BundleException(
                    'id_remap_collision',
                    422,
                    "Remapped UUID in '{$namespace}' collided with source ID '{$sourceId}'.",
                );
            }
        }
    }

    public function remapReferenceTarget(string $kind, string $target): string
    {
        if ($kind === 'file') {
            return $this->lookup('file', $target) ?? throw new BundleException('missing_remapped_file', 422, 'Missing imported file.');
        }
        if (in_array($kind, ['node', 'document', 'page', 'section'], true)) {
            if (isset($this->preservedHandles[$target])) {
                return $target;
            }

            // A handle keeps its meaning on the empty target site. Only identifiers change.
            return ! Str::isUuid($target) ? $target : $this->lookup('document', $target) ?? throw new BundleException('invalid_id_map', 422, 'Missing imported document.');
        }

        return $target;
    }

    /**
     * Remaps document/site/file/node UUID references inside a v2 document JSON payload.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public function remapDocumentPayload(array $document, string $targetDocumentId, string $targetSiteId): array
    {
        $remapped = $document;
        $remapped['documentId'] = strtolower($targetDocumentId);
        $nodeId = $document['nodeId'] ?? null;
        $remapped['nodeId'] = is_string($nodeId) ? $this->remapReferenceTarget('document', $nodeId) : $remapped['documentId'];
        if (array_key_exists('siteId', $remapped)) {
            $remapped['siteId'] = strtolower($targetSiteId);
        }
        if (isset($remapped['parentId']) && is_string($remapped['parentId'])) {
            $remapped['parentId'] = $this->remapReferenceTarget('document', $remapped['parentId']);
        }
        if (is_string($remapped['seo']['ogImageId'] ?? null) && $remapped['seo']['ogImageId'] !== '') {
            $remapped['seo']['ogImageId'] = $this->remapReferenceTarget('file', $remapped['seo']['ogImageId']);
        }
        if (isset($remapped['values']) && is_array($remapped['values'])) {
            foreach ($remapped['values'] as $key => $value) {
                if (is_array($value) && is_string($value['fileRef'] ?? null)) {
                    $remapped['values'][$key]['fileRef'] = $this->remapReferenceTarget('file', $value['fileRef']);
                }
            }
            if (is_string($remapped['values']['preset'] ?? null)) {
                $remapped['values']['preset'] = $this->remapReferenceTarget('section', $remapped['values']['preset']);
            }
        }
        if (isset($remapped['slots']) && is_array($remapped['slots'])) {
            $remapped['slots'] = $this->remapSlots($remapped['slots']);
        }
        if (isset($remapped['items']) && is_array($remapped['items'])) {
            $remapped['items'] = $this->remapMenuItems($remapped['items']);
        }

        return $remapped;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return list<mixed>
     */
    private function remapMenuItems(array $items): array
    {
        $out = [];
        foreach (array_values($items) as $item) {
            if (is_array($item)) {
                if (isset($item['nodeId']) && is_string($item['nodeId'])) {
                    $item['nodeId'] = $this->remapReferenceTarget('document', $item['nodeId']);
                }
                if (isset($item['targetNodeId']) && is_string($item['targetNodeId'])) {
                    $item['targetNodeId'] = $this->remapReferenceTarget('document', $item['targetNodeId']);
                }
                if (isset($item['children']) && is_array($item['children'])) {
                    $item['children'] = $this->remapMenuItems($item['children']);
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $slots
     * @return array<string, mixed>
     */
    private function remapSlots(array $slots): array
    {
        $out = [];
        foreach ($slots as $slotName => $placements) {
            if (! is_array($placements)) {
                $out[(string) $slotName] = $placements;

                continue;
            }
            $newPlacements = [];
            foreach ($placements as $placement) {
                if (! is_array($placement)) {
                    $newPlacements[] = $placement;

                    continue;
                }
                if (isset($placement['ref']) && is_array($placement['ref'])
                    && isset($placement['ref']['kind'], $placement['ref']['target'])
                    && is_string($placement['ref']['kind'])
                    && is_string($placement['ref']['target'])) {
                    $placement['ref']['target'] = $this->remapReferenceTarget($placement['ref']['kind'], $placement['ref']['target']);
                }
                if (isset($placement['preset']) && is_string($placement['preset'])) {
                    $placement['preset'] = $this->remapReferenceTarget('document', $placement['preset']);
                }
                if (isset($placement['overrides']) && is_array($placement['overrides'])) {
                    $overrides = [];
                    foreach ($placement['overrides'] as $fieldId => $val) {
                        if (is_array($val)) {
                            if (isset($val['fileRef']) && is_string($val['fileRef'])) {
                                $val['fileRef'] = $this->remapReferenceTarget('file', $val['fileRef']);
                            }
                            if (isset($val['nodeId']) && is_string($val['nodeId'])) {
                                $val['nodeId'] = $this->remapReferenceTarget('document', $val['nodeId']);
                            }
                        }
                        $overrides[(string) $fieldId] = $val;
                    }
                    $placement['overrides'] = $overrides;
                }
                if (isset($placement['slots']) && is_array($placement['slots'])) {
                    $placement['slots'] = $this->remapSlots($placement['slots']);
                }
                $newPlacements[] = $placement;
            }
            $out[(string) $slotName] = $newPlacements;
        }

        return $out;
    }
}
