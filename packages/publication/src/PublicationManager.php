<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use FlexCMS\Media\Publication\PreparedPlacement;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Publication\Data\PublicationReceipt;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use FlexCMS\Publication\Queries\ResolvePage;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Clean, typed facade for preparing/publishing generations, rolling back,
 * and reading live published pages.
 */
final readonly class PublicationManager
{
    public function __construct(
        private GenerationRepository $generations,
        private PreparePublication $prepare,
        private Publish $publish,
        private ResolvePage $resolvePage,
        private ReadPublishedPage $reader,
        private ReservedSubtreeRegistry $reservedSubtrees,
    ) {}

    public function currentHead(SiteScope $scope): GenerationRef
    {
        return $this->generations->head($scope);
    }

    public function loadManifest(SiteScope $scope, ?int $generation = null): ?Manifest
    {
        $ref = $generation === null
            ? $this->generations->head($scope)
            : new GenerationRef($scope->installationId, $scope->siteId, $generation);

        if ($ref->generation === null) {
            return null;
        }

        return $this->generations->load($scope, $ref);
    }

    /** @return list<array<string, mixed>> */
    public function history(SiteScope $scope): array
    {
        return $this->generations->listGenerations($scope);
    }

    public function prepare(
        SiteScope $scope,
        Viewer $viewer,
        ChangeSet $changeSet,
        string $sessionId,
    ): PublicationCandidate {
        return $this->prepare->handle($scope, $viewer, $changeSet, $sessionId);
    }

    public function publish(SiteScope $scope, Viewer $viewer, PublishInput $input): PublicationReceipt
    {
        return $this->publish->handle($scope, $viewer, $input);
    }

    /**
     * Convenience single-call publish: prepares and immediately commits a ChangeSet.
     */
    public function publishChanges(
        SiteScope $scope,
        Viewer $viewer,
        ChangeSet $changeSet,
        string $sessionId,
        ?string $operationKey = null,
    ): PublicationReceipt {
        $candidate = $this->prepare->handle($scope, $viewer, $changeSet, $sessionId);

        return $this->publish->handle(
            $scope,
            $viewer,
            PublishInput::fromCandidate($candidate, $operationKey ?? bin2hex(random_bytes(24))),
        );
    }

    /**
     * Rolls back the active head to a previous generation while preserving grants
     * referenced by the target manifest.
     *
     * @param  list<PreparedPlacement>  $grants
     */
    public function rollbackTo(
        SiteScope $scope,
        Viewer $viewer,
        int $targetGeneration,
        string $sessionId,
        array $grants = [],
        ?string $operationKey = null,
    ): PublicationReceipt {
        $base = $this->loadManifest($scope);
        $source = $this->loadManifest($scope, $targetGeneration);
        if (! $base instanceof Manifest || ! $source instanceof Manifest || $source->generation >= $base->generation) {
            throw new Exceptions\PublicationException('invalid_rollback_target', 409, "Cannot rollback to generation g{$targetGeneration}.");
        }

        $removed = [];
        foreach ($base->nodes as $id => $locales) {
            foreach (array_diff_key($locales, $source->nodes[$id] ?? []) as $locale => $revision) {
                $removed[$id][$locale] = $revision;
            }
        }

        $changeSet = new ChangeSet(
            baseGeneration: $base->generation,
            revisions: $source->nodes,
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

    public function resolve(SiteScope $scope, Viewer $viewer, PageRequest $request): PageView
    {
        return $this->resolvePage->handle($scope, $viewer, $request);
    }

    /** @return array<string, mixed> */
    public function renderPage(SiteScope $scope, Viewer $viewer, string $rawUri, string $requestHost = ''): array
    {
        return $this->reader->handle($scope, $viewer, $rawUri, $requestHost);
    }
}
