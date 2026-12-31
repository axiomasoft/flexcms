<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Documents\ValidateDocument;
use Flex\Media\Publication\PlacementRef;
use Flex\Media\Publication\PlacementVisibilityService;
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
        $ctx = ScopeContext::from($scope)->toExecutionContext();

        return new DocumentKey($ctx, $nodeId, $locale);
    }

    public static function readRevision(DocumentRepository $repo, object $scope, RevisionKey $key): Revision
    {
        /** @var Revision $rev */
        $rev = self::call($repo, 'read', [ScopeContext::from($scope)->toExecutionContext(), $key]);

        return $rev;
    }

    public static function readReferences(DocumentRepository $repo, object $scope, RevisionKey $key, ?NodeKind $kind = null): ReferenceSet
    {
        /** @var ReferenceSet $refs */
        $refs = self::call($repo, 'readReferences', [ScopeContext::from($scope)->toExecutionContext(), $key, $kind]);

        return $refs;
    }

    /** @return list<string> */
    public static function sectionIds(DocumentRepository $repo, object $scope): array
    {
        /** @var list<string> $ids */
        $ids = self::call($repo, 'sectionIds', [ScopeContext::from($scope)->toExecutionContext()]);

        return $ids;
    }

    /** @return list<DocumentKey> */
    public static function pageKeys(DocumentRepository $repo, object $scope): array
    {
        /** @var list<DocumentKey> $keys */
        $keys = self::call($repo, 'pageKeys', [ScopeContext::from($scope)->toExecutionContext()]);

        return $keys;
    }

    public static function latestRevisionNumber(DocumentRepository $repo, object $scope, DocumentKey $key): int
    {
        $num = self::call($repo, 'latestRevisionNumber', [ScopeContext::from($scope)->toExecutionContext(), $key]);

        return is_int($num) ? $num : 0;
    }

    public static function collectReferences(CollectReferences $collector, object $scope, ValidatedDocument $doc, RevisionKey $key): ReferenceSet
    {
        /** @var ReferenceSet $refs */
        $refs = self::call($collector, 'handle', [ScopeContext::from($scope)->toExecutionContext(), $doc, $key]);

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
        self::call($validator, 'handle', [ScopeContext::from($scope)->toExecutionContext(), $viewer, $draft, $shared, $locked, $theme]);
    }

    /** @return array{0: mixed, 1: mixed} */
    public static function placementPair(PlacementVisibilityService $service, object $scope, PlacementRef $ref): array
    {
        $res = self::call($service, 'pair', [ScopeContext::from($scope)->toExecutionContext(), $ref]);

        return is_array($res) && array_key_exists(0, $res) && array_key_exists(1, $res)
            ? [$res[0], $res[1]]
            : [null, null];
    }

    public static function placementAllowed(PlacementVisibilityService $service, object $scope, mixed $source, mixed $row): void
    {
        self::call($service, 'allowed', [ScopeContext::from($scope)->toExecutionContext(), $source, $row]);
    }

    public static function isPlacementActive(
        PlacementVisibilityService $service,
        object $scope,
        string $placementId,
        int $version,
        string $fileId,
    ): bool {
        $res = self::call($service, 'isPublishedPlacementActive', [ScopeContext::from($scope)->toExecutionContext(), $placementId, $version, $fileId]);

        return $res === true;
    }

    /** @param list<mixed> $args */
    private static function call(object $target, string $method, array $args): mixed
    {
        return (new ReflectionClass($target))->getMethod($method)->invokeArgs($target, $args);
    }
}
