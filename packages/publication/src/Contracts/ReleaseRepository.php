<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use DateTimeImmutable;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishedGrantKey;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\RouteMap;
use Illuminate\Database\ConnectionInterface;

/**
 * Public repository contract over Publication-owned tables (`pub_releases`,
 * `pub_release_heads`, `pub_routes`, `pub_preview_tokens`).
 */
interface ReleaseRepository
{
    public function db(): ConnectionInterface;

    public function ensureHead(ExecutionContext $scope): void;

    public function head(ExecutionContext $scope): ReleaseRef;

    public function lockHead(ExecutionContext $scope): ReleaseRef;

    public function sharedLockHead(ExecutionContext $scope): void;

    public function load(ExecutionContext $scope, ReleaseRef $ref): ?Manifest;

    /** @return ?array<string, mixed> */
    public function findReceiptByOperationKey(ExecutionContext $scope, string $operationKey): ?array;

    public function insertRelease(
        ExecutionContext $scope,
        Manifest $manifest,
        string $operationKey,
        string $inputHash,
        string $subjectId,
        string $impactHash,
        string $eventId,
        DateTimeImmutable $createdAt,
    ): void;

    public function insertRoutes(ExecutionContext $scope, int $releaseNo, RouteMap $routeMap): void;

    public function advance(ExecutionContext $scope, ExpectedHead $expected, Manifest $manifest): bool;

    /** @return ?array{release_no: int, locale: string, kind: string, owner: string, target: string, canonical_path: ?string} */
    public function resolveRoute(
        ExecutionContext $scope,
        string $locale,
        string $normalizedPath,
        ?int $pinnedReleaseNo = null,
    ): ?array;

    public function containsPlacementInActiveHead(ExecutionContext $scope, PublishedGrantKey $key): bool;

    public function isPlacementRetained(ExecutionContext $scope, string $grantId, int $version): bool;

    /** @return list<array<string, mixed>> */
    public function listReleases(ExecutionContext $scope): array;

    /** @return list<array<string, mixed>> */
    public function listRoutesForRelease(ExecutionContext $scope, int $releaseNo): array;

    public function issuePreviewToken(
        ExecutionContext $scope,
        string $documentId,
        string $locale,
        int $draftVersion,
        string $issuedBy,
        DateTimeImmutable $expiresAt,
        ?string $tokenHash = null,
    ): string;

    /** @return ?array{installation_id: string, site_id: string, document_id: string, locale: string, draft_version: int, issued_by: string, expires_at: string} */
    public function consumePreviewToken(ExecutionContext $scope, string $tokenHash, ?DateTimeImmutable $now = null): ?array;
}
