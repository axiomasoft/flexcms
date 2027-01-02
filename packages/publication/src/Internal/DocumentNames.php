<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\Slot;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Support\Str;

/**
 * Aligns UUID and handle names of the same document against the active release manifest.
 * Zero queries when no UUID keys or references are present.
 */
final class DocumentNames
{
    /**
     * Maps every key in $ids to the key used by $reference when the same document is present,
     * otherwise to its handle.
     *
     * @param  array<array-key, mixed>  $reference
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public static function map(DocumentRepository $documents, ExecutionContext $scope, array $reference, array $ids): array
    {
        $refKeys = array_map(strval(...), array_keys($reference));
        $uuids = array_values(array_unique(array_filter(
            [...$refKeys, ...$ids],
            static fn (string $id): bool => Str::isUuid($id),
        )));
        $handles = $uuids === [] ? [] : $documents->handles($scope, $uuids);
        $lowerHandles = [];
        foreach ($handles as $uuid => $handle) {
            $lowerHandles[strtolower($uuid)] = $handle;
        }
        $activeByHandle = [];
        foreach ($refKeys as $refKey) {
            $handle = $lowerHandles[strtolower($refKey)] ?? $refKey;
            $activeByHandle[$handle] ??= $refKey;
        }

        $names = [];
        foreach ($ids as $id) {
            if (array_key_exists($id, $reference)) {
                $names[$id] = $id;

                continue;
            }
            $handle = Str::isUuid($id) ? ($lowerHandles[strtolower($id)] ?? $id) : $id;
            $names[$id] = isset($reference[$handle]) ? $handle : ($activeByHandle[$handle] ?? $handle);
        }

        return $names;
    }

    /**
     * Merges handle-keyed latest revisions onto a potentially UUID-keyed base manifest without duplicating documents.
     *
     * @param  array<string, array<string, int>>  $baseDocs
     * @param  array<string, array<string, int>>  $latest
     * @return array<string, array<string, int>>
     */
    public static function merge(DocumentRepository $documents, ExecutionContext $scope, array $baseDocs, array $latest): array
    {
        $names = self::map($documents, $scope, $baseDocs, array_map(strval(...), array_keys($latest)));
        $merged = $baseDocs;
        foreach ($latest as $nodeId => $locales) {
            $key = $names[(string) $nodeId] ?? (string) $nodeId;
            $merged[$key] = $locales + ($merged[$key] ?? []);
        }

        return $merged;
    }

    /**
     * Renames document map keys according to $reference.
     *
     * @param  array<string, array<string, int>>  $reference
     * @param  array<string, array<string, int>>  $documentsMap
     * @return array<string, array<string, int>>
     */
    public static function align(DocumentRepository $documents, ExecutionContext $scope, array $reference, array $documentsMap): array
    {
        $names = self::map($documents, $scope, $reference, array_map(strval(...), array_keys($documentsMap)));
        $aligned = [];
        foreach ($documentsMap as $id => $locales) {
            $key = $names[(string) $id] ?? (string) $id;
            $aligned[$key] = $locales;
        }

        return $aligned;
    }

    /**
     * Resolves UUID references inside revision bodies (parentId, targetNodeId, preset, overrides.*.nodeId)
     * to the manifest key under which the target lives in $revs. Zero queries when no UUID refs exist.
     *
     * @param  array<string, array<string, Revision>>  $revs
     * @return array<string, string>  Lowercased UUID => manifest key in $revs.
     */
    public static function referenceAliases(DocumentRepository $documents, ExecutionContext $scope, array $revs): array
    {
        $uuids = [];
        $collect = static function (?string $value) use (&$uuids): void {
            if ($value !== null && Str::isUuid($value)) {
                $uuids[strtolower($value)] = $value;
            }
        };
        foreach ($revs as $locales) {
            foreach ($locales as $rev) {
                if ($rev->body instanceof PageBody) {
                    $collect($rev->body->parentId);
                    self::collectSlotUuids($rev->body->slots, $collect);
                } elseif ($rev->body instanceof SectionBody) {
                    $preset = $rev->body->values['preset'] ?? null;
                    if (is_string($preset)) {
                        $collect($preset);
                    }
                } elseif ($rev->body instanceof MenuBody) {
                    foreach ($rev->body->items as $item) {
                        $collect($item->targetNodeId);
                        foreach ($item->children as $child) {
                            $collect($child->targetNodeId);
                        }
                    }
                }
            }
        }
        if ($uuids === []) {
            return [];
        }

        $keys = array_map(strval(...), array_keys($revs));
        $names = self::map($documents, $scope, $revs, array_values($uuids));
        $aliases = [];
        foreach ($uuids as $lower => $raw) {
            $mapped = $names[$raw] ?? null;
            if ($mapped !== null && in_array($mapped, $keys, true)) {
                $aliases[$lower] = $mapped;
            }
        }

        return $aliases;
    }

    /**
     * @param  array<string, Slot>  $slots
     * @param  callable(?string): void  $collect
     */
    private static function collectSlotUuids(array $slots, callable $collect): void
    {
        foreach ($slots as $slot) {
            foreach ($slot->placements as $placement) {
                $collect($placement->preset);
                foreach ($placement->overrides as $value) {
                    if (is_array($value) && is_string($value['nodeId'] ?? null)) {
                        $collect($value['nodeId']);
                    }
                }
                if ($placement->slots !== []) {
                    self::collectSlotUuids($placement->slots, $collect);
                }
            }
        }
    }
}
