<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

use CoreX\Context\Data\PhysicalBinding;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Sites\SiteScope;

final readonly class PublicationCandidate
{
    /**
     * @param  array<string, array<string, string>>  $revisionHashes  nodeId => locale => document_hash
     * @param  array<string, array{entityType: string, entityId: string, locale: string, canonicalSlug: string}>  $catalogVerifications
     */
    public function __construct(
        public string $candidateId,
        public string $impactRef,
        public SiteScope $scope,
        public string $ownerId,
        public string $permissionVersion,
        public string $release,
        public string $theme,
        public ?int $baseGeneration,
        public int $nextGeneration,
        public ChangeSet $changeSet,
        public Manifest $manifest,
        public ImpactReport $impact,
        public RouteMap $routeMap,
        public string $inputHash,
        public DateTimeImmutable $preparedAt,
        public DateTimeImmutable $expiresAt,
        public string $sessionId,
        public array $revisionHashes,
        public ?string $fallbackPackage = null,
        public array $catalogVerifications = [],
    ) {}

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'manifestRef' => $this->candidateId,
            'impactRef' => $this->impactRef,
            'baseGeneration' => $this->baseGeneration,
            'nextGeneration' => $this->nextGeneration,
            'release' => $this->release,
            'theme' => $this->theme,
            'manifestHash' => $this->manifest->manifestHash,
            'impactHash' => $this->impact->impactHash,
            'inputHash' => $this->inputHash,
            'expiresAt' => $this->expiresAt->format(DATE_ATOM),
            'impact' => $this->impact->toArray(),
        ];
    }

    /** @return array<string, mixed> */
    public function toCacheArray(): array
    {
        return [
            'candidateId' => $this->candidateId,
            'impactRef' => $this->impactRef,
            'scope' => [
                'installationId' => $this->scope->installationId,
                'accountId' => $this->scope->accountId,
                'siteId' => $this->scope->siteId,
                'locale' => $this->scope->locale,
                'version' => $this->scope->version,
                'channel' => $this->scope->channel,
                'physical' => [
                    'deploymentId' => $this->scope->physical->deploymentId,
                    'bindingId' => $this->scope->physical->bindingId,
                    'bindingGeneration' => $this->scope->physical->bindingGeneration,
                    'accountIncarnation' => $this->scope->physical->accountIncarnation,
                    'restoreEpoch' => $this->scope->physical->restoreEpoch,
                ],
            ],
            'ownerId' => $this->ownerId,
            'permissionVersion' => $this->permissionVersion,
            'release' => $this->release,
            'theme' => $this->theme,
            'baseGeneration' => $this->baseGeneration,
            'nextGeneration' => $this->nextGeneration,
            'changeSet' => $this->changeSet->toCacheArray(),
            'manifest' => $this->manifest->toArray(),
            'impact' => $this->impact->toArray(),
            'routeMap' => $this->routeMap->toArray(),
            'inputHash' => $this->inputHash,
            'preparedAt' => $this->preparedAt->format(DATE_ATOM),
            'expiresAt' => $this->expiresAt->format(DATE_ATOM),
            'sessionId' => $this->sessionId,
            'revisionHashes' => $this->revisionHashes,
            'fallbackPackage' => $this->fallbackPackage,
            'catalogVerifications' => $this->catalogVerifications,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromCacheArray(array $data, ?CatalogRouteAdapter $catalogAdapter = null): self
    {
        $s = $data['scope'];
        $p = $s['physical'];
        $scope = new SiteScope(
            installationId: (string) $s['installationId'],
            accountId: (string) $s['accountId'],
            workspaceId: null,
            siteId: (string) $s['siteId'],
            locale: (string) $s['locale'],
            physical: new PhysicalBinding(
                deploymentId: (string) $p['deploymentId'],
                bindingId: (string) $p['bindingId'],
                bindingGeneration: (int) $p['bindingGeneration'],
                accountIncarnation: (string) $p['accountIncarnation'],
                restoreEpoch: (string) $p['restoreEpoch'],
            ),
            version: (int) $s['version'],
            channel: is_array($s['channel'] ?? null) ? $s['channel'] : null,
        );

        $revisionHashes = [];
        if (is_array($data['revisionHashes'] ?? null)) {
            foreach ($data['revisionHashes'] as $nodeId => $locales) {
                if (! is_array($locales)) {
                    continue;
                }
                foreach ($locales as $locale => $hash) {
                    if (is_string($hash)) {
                        $revisionHashes[(string) $nodeId][(string) $locale] = $hash;
                    }
                }
            }
        }

        $catalogVerifications = [];
        if (is_array($data['catalogVerifications'] ?? null)) {
            foreach ($data['catalogVerifications'] as $key => $entry) {
                if (is_array($entry)
                    && is_string($entry['entityType'] ?? null)
                    && is_string($entry['entityId'] ?? null)
                    && is_string($entry['locale'] ?? null)
                    && is_string($entry['canonicalSlug'] ?? null)) {
                    $catalogVerifications[(string) $key] = [
                        'entityType' => $entry['entityType'],
                        'entityId' => $entry['entityId'],
                        'locale' => $entry['locale'],
                        'canonicalSlug' => $entry['canonicalSlug'],
                    ];
                }
            }
        }

        return new self(
            candidateId: (string) $data['candidateId'],
            impactRef: (string) $data['impactRef'],
            scope: $scope,
            ownerId: (string) $data['ownerId'],
            permissionVersion: (string) $data['permissionVersion'],
            release: (string) $data['release'],
            theme: (string) $data['theme'],
            baseGeneration: isset($data['baseGeneration']) ? (int) $data['baseGeneration'] : null,
            nextGeneration: (int) $data['nextGeneration'],
            changeSet: ChangeSet::fromCacheArray($data['changeSet'], $catalogAdapter),
            manifest: Manifest::fromArray($data['manifest']),
            impact: ImpactReport::fromArray($data['impact']),
            routeMap: RouteMap::fromArray($data['routeMap']),
            inputHash: (string) $data['inputHash'],
            preparedAt: new DateTimeImmutable((string) $data['preparedAt'], new DateTimeZone('UTC')),
            expiresAt: new DateTimeImmutable((string) $data['expiresAt'], new DateTimeZone('UTC')),
            sessionId: (string) $data['sessionId'],
            revisionHashes: $revisionHashes,
            fallbackPackage: isset($data['fallbackPackage']) ? (string) $data['fallbackPackage'] : null,
            catalogVerifications: $catalogVerifications,
        );
    }
}
