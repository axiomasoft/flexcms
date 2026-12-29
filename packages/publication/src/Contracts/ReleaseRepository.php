<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use DateTimeImmutable;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Data\ReleaseRef;
use FlexCMS\Publication\Data\RouteMap;
use Illuminate\Database\ConnectionInterface;

/**
 * Public repository contract over Publication-owned tables (`pub_releases`,
 * `pub_release_heads`, `pub_routes`, `pub_preview_tokens`).
 */
interface ReleaseRepository
{
    public function db(): ConnectionInterface;

    public function ensureHead(object $scope): void;

    public function head(object $scope): ReleaseRef;

    public function lockHead(object $scope): ReleaseRef;

    public function sharedLockHead(object $scope): void;

    public function load(object $scope, ReleaseRef $ref): ?Manifest;

    /** @return ?array<string, mixed> */
    public function findReceiptByOperationKey(object $scope, string $operationKey): ?array;

    public function insertRelease(
        object $scope,
        Manifest $manifest,
        string $operationKey,
        string $inputHash,
        string $subjectId,
        string $impactHash,
        string $eventId,
        DateTimeImmutable $createdAt,
    ): void;

    public function insertRoutes(object $scope, int $releaseNo, RouteMap $routeMap): void;

    public function advance(object $scope, ExpectedHead $expected, Manifest $manifest): bool;

    /** @return ?array{release_no: int, locale: string, kind: string, owner: string, target: string, canonical_path: ?string} */
    public function resolveRoute(
        object $scope,
        string $locale,
        string $normalizedPath,
        ?int $pinnedReleaseNo = null,
    ): ?array;

    public function containsPlacementInActiveHead(object $scope, PublishedGrantKey $key): bool;

    public function isPlacementRetained(object $scope, string $grantId, int $version): bool;

    /** @return list<array<string, mixed>> */
    public function listReleases(object $scope): array;

    /** @return list<array<string, mixed>> */
    public function listRoutesForRelease(object $scope, int $releaseNo): array;

    public function issuePreviewToken(
        object $scope,
        string $documentId,
        string $locale,
        int $draftVersion,
        string $issuedBy,
        DateTimeImmutable $expiresAt,
        ?string $tokenHash = null,
    ): string;

    /** @return ?array{installation_id: string, site_id: string, document_id: string, locale: string, draft_version: int, issued_by: string, expires_at: string} */
    public function consumePreviewToken(object $scope, string $tokenHash, ?DateTimeImmutable $now = null): ?array;
}
