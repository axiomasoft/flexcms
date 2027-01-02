<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\CatalogRouteAdapter;
use Flex\Publication\Internal\CanonicalJson;

readonly class ReleaseCandidate
{
    public ?int $baseGeneration;

    public int $nextGeneration;

    /**
     * @param  array<string, array<string, string>>  $revisionHashes  documentId => locale => document_hash
     * @param  array<string, array{entityType: string, entityId: string, locale: string, canonicalSlug: string}>  $catalogVerifications
     */
    public function __construct(
        public string $candidateId,
        public string $impactRef,
        public ExecutionContext $scope,
        public string $ownerId,
        public string $permissionVersion,
        public string $release,
        public string $theme,
        public ?int $baseReleaseNo,
        public int $nextReleaseNo,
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
    ) {
        $this->baseGeneration = $baseReleaseNo;
        $this->nextGeneration = $nextReleaseNo;
    }

    public static function manifestRef(Manifest $manifest, ImpactReport $impact, string $purpose): string
    {
        $digest = $purpose === 'extension_fallback'
            ? $manifest->manifestHash
            : CanonicalJson::hash([$manifest->manifestHash, $impact->impactHash]);

        return 'manifest-'.substr($digest, 0, 16).'-r'.$manifest->releaseNo;
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'manifestRef' => $this->candidateId,
            'impactRef' => $this->impactRef,
            'baseReleaseNo' => $this->baseReleaseNo,
            'nextReleaseNo' => $this->nextReleaseNo,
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
            'scope' => $this->scope->toScalarProjection(),
            'ownerId' => $this->ownerId,
            'permissionVersion' => $this->permissionVersion,
            'release' => $this->release,
            'theme' => $this->theme,
            'baseReleaseNo' => $this->baseReleaseNo,
            'nextReleaseNo' => $this->nextReleaseNo,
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
        $rawScope = is_array($data['scope'] ?? null) ? $data['scope'] : [];
        $scopeMap = [];
        foreach ($rawScope as $k => $v) {
            $scopeMap[(string) $k] = $v;
        }
        $scope = ExecutionContext::fromScalarProjection($scopeMap);

        $revisionHashes = [];
        if (is_array($data['revisionHashes'] ?? null)) {
            foreach ($data['revisionHashes'] as $docId => $locales) {
                if (! is_array($locales)) {
                    continue;
                }
                foreach ($locales as $locale => $hash) {
                    if (is_string($hash)) {
                        $revisionHashes[(string) $docId][(string) $locale] = $hash;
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

        $rawBase = $data['baseReleaseNo'] ?? $data['baseGeneration'] ?? null;
        $rawNext = $data['nextReleaseNo'] ?? $data['nextGeneration'] ?? 1;

        return new self(
            candidateId: (string) $data['candidateId'],
            impactRef: (string) $data['impactRef'],
            scope: $scope,
            ownerId: (string) $data['ownerId'],
            permissionVersion: (string) $data['permissionVersion'],
            release: (string) $data['release'],
            theme: (string) $data['theme'],
            baseReleaseNo: is_int($rawBase) || is_string($rawBase) ? (int) $rawBase : null,
            nextReleaseNo: is_int($rawNext) || is_string($rawNext) ? (int) $rawNext : 1,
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
