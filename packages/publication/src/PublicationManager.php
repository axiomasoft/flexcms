<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Media\Publication\PreparedPlacement;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\ReleaseReceipt;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\RenderedPageResponse;
use Flex\Publication\Internal\ScopeContext;
use Flex\Publication\Queries\ReadPublishedPage;
use Flex\Publication\Queries\ResolvePage;

/**
 * Clean, typed facade for preparing/publishing releases, rolling back via a new release_no,
 * and reading live published pages.
 */
final readonly class PublicationManager
{
    public function __construct(
        private ReleaseRepository $releases,
        private PrepareRelease $prepare,
        private PublishRelease $publish,
        private ResolvePage $resolvePage,
        private ReadPublishedPage $reader,
        private ReservedSubtreeRegistry $reservedSubtrees,
    ) {}

    public function currentHead(object $scope): ReleaseRef
    {
        return $this->releases->head($scope);
    }

    public function loadManifest(object $scope, ?int $releaseNo = null): ?Manifest
    {
        $ctx = ScopeContext::from($scope);
        $ref = $releaseNo === null
            ? $this->releases->head($ctx)
            : new ReleaseRef($ctx->installationId, $ctx->siteId, $releaseNo);

        if ($ref->releaseNo === null) {
            return null;
        }

        return $this->releases->load($ctx, $ref);
    }

    /** @return list<array<string, mixed>> */
    public function history(object $scope): array
    {
        return $this->releases->listReleases($scope);
    }

    public function prepare(
        object $scope,
        object $viewer,
        ChangeSet $changeSet,
        string $sessionId,
    ): ReleaseCandidate {
        return $this->prepare->handle($scope, $viewer, $changeSet, $sessionId);
    }

    public function publish(object $scope, object $viewer, PublishInput $input): ReleaseReceipt
    {
        return $this->publish->handle($scope, $viewer, $input);
    }

    public function publishChanges(
        object $scope,
        object $viewer,
        ChangeSet $changeSet,
        string $sessionId,
        ?string $operationKey = null,
    ): ReleaseReceipt {
        $candidate = $this->prepare->handle($scope, $viewer, $changeSet, $sessionId);

        return $this->publish->handle(
            $scope,
            $viewer,
            PublishInput::fromCandidate($candidate, $operationKey ?? bin2hex(random_bytes(24))),
        );
    }

    /**
     * Rolls back the active head to a previous release by creating a NEW release_no.
     *
     * @param  list<PreparedPlacement>  $grants
     */
    public function rollbackTo(
        object $scope,
        object $viewer,
        int $targetReleaseNo,
        string $sessionId,
        array $grants = [],
        ?string $operationKey = null,
    ): ReleaseReceipt {
        $base = $this->loadManifest($scope);
        $source = $this->loadManifest($scope, $targetReleaseNo);
        if (! $base instanceof Manifest || ! $source instanceof Manifest || $source->releaseNo >= $base->releaseNo) {
            throw new Exceptions\PublicationException('invalid_rollback_target', 409, "Cannot rollback to release r{$targetReleaseNo}.");
        }

        $removed = [];
        foreach ($base->documents as $id => $locales) {
            foreach (array_diff_key($locales, $source->documents[$id] ?? []) as $locale => $revision) {
                $removed[$id][$locale] = $revision;
            }
        }

        $changeSet = new ChangeSet(
            baseGeneration: $base->releaseNo,
            revisions: $source->documents,
            snapshots: $source->snapshots,
            grants: $grants,
            theme: $source->theme,
            release: $source->release,
            purpose: 'rollback',
            reservedSubtrees: $this->reservedSubtrees->all(),
            supportedLocales: $base->supportedLocales,
            withdrawals: $removed,
        );

        return $this->publishChanges($scope, $viewer, $changeSet, $sessionId, $operationKey);
    }

    public function resolve(object $scope, ?object $viewer, PageRequest $request): PageView
    {
        return $this->resolvePage->handle($scope, $viewer, $request);
    }

    /** @return array<string, mixed> */
    public function renderPage(object $scope, ?object $viewer, string $rawUri, string $requestHost = ''): array
    {
        return $this->reader->handle($scope, $viewer, $rawUri, $requestHost);
    }

    public function renderPageResponse(object $scope, ?object $viewer, string $rawUri, string $requestHost = ''): RenderedPageResponse
    {
        return $this->reader->renderResponse($scope, $viewer, $rawUri, $requestHost);
    }
}
