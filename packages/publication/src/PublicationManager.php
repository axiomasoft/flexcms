<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Publication\PreparedPlacement;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ApprovalConsumption;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PageRequest;
use Flex\Publication\Data\PageView;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\ReleaseReceipt;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\ReleaseSummary;
use Flex\Publication\Data\RenderedPageResponse;
use Flex\Publication\Internal\DocumentNames;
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
        private DocumentRepository $documents,
    ) {}

    public function currentHead(ExecutionContext $scope): ReleaseRef
    {
        return $this->releases->head($scope);
    }

    public function loadManifest(ExecutionContext $scope, ?int $releaseNo = null): ?Manifest
    {
        $ref = $releaseNo === null
            ? $this->releases->head($scope)
            : new ReleaseRef($scope->installationId, $scope->scope->scopeId, $releaseNo);

        if ($ref->releaseNo === null) {
            return null;
        }

        return $this->releases->load($scope, $ref);
    }

    /** @return list<ReleaseSummary> */
    public function history(ExecutionContext $scope): array
    {
        return array_map(
            ReleaseSummary::fromRow(...),
            $this->releases->listReleases($scope),
        );
    }

    public function prepare(
        ExecutionContext $scope,
        Principal $viewer,
        ChangeSet $changeSet,
        string $sessionId,
    ): ReleaseCandidate {
        return $this->prepare->handle($scope, $viewer, $changeSet, $sessionId);
    }

    public function publish(ExecutionContext $scope, Principal $viewer, PublishInput $input): ReleaseReceipt
    {
        return $this->publish->handle($scope, $viewer, $input);
    }

    public function publishChanges(
        ExecutionContext $scope,
        Principal $viewer,
        ChangeSet $changeSet,
        string $sessionId,
        ?string $operationKey = null,
        ?ApprovalConsumption $approval = null,
    ): ReleaseReceipt {
        // Approval items bind document revisions, but cannot authorize a new file version.
        $prepareImages = ! $approval instanceof ApprovalConsumption && $changeSet->purpose === 'publish' && $changeSet->grants === [];
        $candidate = $this->prepare->handle($scope, $viewer, $changeSet, $sessionId, prepareImages: $prepareImages);

        return $this->publish->handle(
            $scope,
            $viewer,
            PublishInput::fromCandidate($candidate, $operationKey ?? bin2hex(random_bytes(24)), $approval),
        );
    }

    /**
     * Rolls back the active head to a previous release by creating a NEW release_no.
     *
     * @param  list<PreparedPlacement>  $grants
     */
    public function rollbackTo(
        ExecutionContext $scope,
        Principal $viewer,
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

        $pinned = [];
        foreach ($source->placements as $entry) {
            if (! is_array($entry)) {
                throw new Exceptions\PublicationException('media_not_ready', 409);
            }
            try {
                $receipt = PreparedPlacement::fromManifest($entry);
            } catch (\InvalidArgumentException $error) {
                throw new Exceptions\PublicationException('media_not_ready', 409, previous: $error);
            }
            $pinned[$receipt->ref->id] = $receipt;
        }
        foreach ($grants as $grant) {
            if (! isset($pinned[$grant->ref->id]) || ! $pinned[$grant->ref->id]->equals($grant)) {
                throw new Exceptions\PublicationException('grant_changed', 409);
            }
        }

        $sourceDocuments = DocumentNames::align($this->documents, $scope, $base->documents, $source->documents);
        $removed = [];
        foreach ($base->documents as $id => $locales) {
            foreach (array_diff_key($locales, $sourceDocuments[$id] ?? []) as $locale => $revision) {
                $removed[strval($id)][$locale] = $revision;
            }
        }

        $changeSet = new ChangeSet(
            baseGeneration: $base->releaseNo,
            revisions: $sourceDocuments,
            snapshots: $source->snapshots,
            grants: array_values($pinned),
            theme: $source->theme,
            release: $source->release,
            purpose: 'rollback',
            lockedValuesByInstance: $source->lockedValues,
            themeDefaultsByBlock: $source->themeDefaults,
            canonicalDomain: $source->canonicalDomain !== '' ? $source->canonicalDomain : null,
            supportedLocales: $source->supportedLocales,
            withdrawals: $removed,
            defaultLocale: $source->locale !== '' ? $source->locale : null,
        );

        return $this->publishChanges($scope, $viewer, $changeSet, $sessionId, $operationKey);
    }

    public function resolve(ExecutionContext $scope, ?Principal $viewer, PageRequest $request): PageView
    {
        return $this->resolvePage->handle($scope, $viewer, $request);
    }

    public function renderPageResponse(ExecutionContext $scope, ?Principal $viewer, string $rawUri, string $requestHost = ''): RenderedPageResponse
    {
        return $this->reader->renderResponse($scope, $viewer, $rawUri, $requestHost);
    }
}
