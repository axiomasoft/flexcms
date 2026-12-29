<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Media\Publication\PlacementRef;
use FlexCMS\Media\Publication\PlacementVisibilityService;
use ReflectionClass;

/**
 * Clean internal adapter bridging untyped `object $scope` / `$viewer` values
 * (passed by legacy host code) to Content/Media services whose signatures are
 * pinned until P08/P09, keeping `packages/publication` free of legacy site imports.
 */
final class ContentBridge
{
    public static function documentKey(object $scope, string $nodeId, string $locale): DocumentKey
    {
        $ref = new ReflectionClass(DocumentKey::class);
        /** @var DocumentKey $key */
        $key = $ref->newInstanceArgs([$scope, $nodeId, $locale]);

        return $key;
    }

    public static function readRevision(DocumentRepository $repo, object $scope, RevisionKey $key): Revision
    {
        /** @var Revision $rev */
        $rev = self::call($repo, 'read', [$scope, $key]);

        return $rev;
    }

    public static function readReferences(DocumentRepository $repo, object $scope, RevisionKey $key, ?NodeKind $kind = null): ReferenceSet
    {
        /** @var ReferenceSet $refs */
        $refs = self::call($repo, 'readReferences', [$scope, $key, $kind]);

        return $refs;
    }

    /** @return list<string> */
    public static function sectionIds(DocumentRepository $repo, object $scope): array
    {
        /** @var list<string> $ids */
        $ids = self::call($repo, 'sectionIds', [$scope]);

        return $ids;
    }

    /** @return list<DocumentKey> */
    public static function pageKeys(DocumentRepository $repo, object $scope): array
    {
        /** @var list<DocumentKey> $keys */
        $keys = self::call($repo, 'pageKeys', [$scope]);

        return $keys;
    }

    public static function latestRevisionNumber(DocumentRepository $repo, object $scope, DocumentKey $key): int
    {
        $num = self::call($repo, 'latestRevisionNumber', [$scope, $key]);

        return is_int($num) ? $num : 0;
    }

    public static function collectReferences(CollectReferences $collector, object $scope, ValidatedDocument $doc, RevisionKey $key): ReferenceSet
    {
        /** @var ReferenceSet $refs */
        $refs = self::call($collector, 'handle', [$scope, $doc, $key]);

        return $refs;
    }

    /**
     * @param  array<string, array<string, mixed>>  $shared
     * @param  array<string, array<string, mixed>>  $locked
     * @param  array<string, array<string, mixed>>  $theme
     */
    public static function validateDocument(
        ValidateDocument $validator,
        object $scope,
        object $viewer,
        object $draft,
        array $shared,
        array $locked,
        array $theme,
    ): void {
        self::call($validator, 'handle', [$scope, $viewer, $draft, $shared, $locked, $theme]);
    }

    /** @return array{0: mixed, 1: mixed} */
    public static function placementPair(PlacementVisibilityService $service, object $scope, PlacementRef $ref): array
    {
        $res = self::call($service, 'pair', [$scope, $ref]);

        return is_array($res) && array_key_exists(0, $res) && array_key_exists(1, $res)
            ? [$res[0], $res[1]]
            : [null, null];
    }

    public static function placementAllowed(PlacementVisibilityService $service, object $scope, mixed $source, mixed $row): void
    {
        self::call($service, 'allowed', [$scope, $source, $row]);
    }

    public static function isPlacementActive(
        PlacementVisibilityService $service,
        object $scope,
        string $placementId,
        int $version,
        string $fileId,
    ): bool {
        $res = self::call($service, 'isPublishedPlacementActive', [$scope, $placementId, $version, $fileId]);

        return $res === true;
    }

    /** @param list<mixed> $args */
    private static function call(object $target, string $method, array $args): mixed
    {
        return (new ReflectionClass($target))->getMethod($method)->invokeArgs($target, $args);
    }
}
