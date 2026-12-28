<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use DateTimeImmutable;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishedGrantKey;
use FlexCMS\Publication\Data\RouteMap;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;

/**
 * Public repository contract over Publication-owned tables (`pub_generations`,
 * `pub_heads`, `pub_routes`), replacing cross-package `Internal\GenerationRows` imports.
 */
interface GenerationRepository
{
    public function db(): ConnectionInterface;

    public function ensureHead(SiteScope $scope): void;

    public function head(SiteScope $scope): GenerationRef;

    public function lockHead(SiteScope $scope): GenerationRef;

    public function sharedLockHead(SiteScope $scope): void;

    public function load(SiteScope $scope, GenerationRef $ref): ?Manifest;

    /** @return ?array<string, mixed> */
    public function findReceiptByOperationKey(SiteScope $scope, string $operationKey): ?array;

    public function insertGeneration(
        SiteScope $scope,
        Manifest $manifest,
        string $operationKey,
        string $inputHash,
        string $subjectId,
        string $impactHash,
        string $eventId,
        DateTimeImmutable $createdAt,
    ): void;

    public function insertRoutes(SiteScope $scope, int $generation, RouteMap $routeMap): void;

    public function advance(SiteScope $scope, ExpectedHead $expected, Manifest $manifest): bool;

    /** @return ?array{generation: int, locale: string, kind: string, owner: string, target: string, canonical_path: ?string} */
    public function resolveRoute(
        SiteScope $scope,
        string $locale,
        string $normalizedPath,
        ?int $pinnedGeneration = null,
    ): ?array;

    public function containsGrantInActiveHead(SiteScope $scope, PublishedGrantKey $key): bool;

    public function isGrantRetained(SiteScope $scope, string $grantId, int $version): bool;

    /** @return list<array<string, mixed>> */
    public function listGenerations(SiteScope $scope): array;

    /** @return list<array<string, mixed>> */
    public function listRoutesForGeneration(SiteScope $scope, int $generation): array;
}
