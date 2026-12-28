<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use FlexCMS\MediaPublication\Contracts\MediaGrantRepository;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Sites\SiteScope;

/**
 * Evaluates live media grant visibility against both the pinned manifest entry
 * and the live RestrictionJournal / MediaGrantRepository on every request
 * (including warm structural cache hits).
 */
final readonly class MediaGrantVisibilityFilter
{
    public function __construct(
        private GenerationRepository $generations,
    ) {}

    /**
     * Indexes manifest grants by "{locale}|{nodeId}|{locationHash}" for O(1) lookup.
     *
     * @return array<string, array<string, mixed>>
     */
    public function indexManifestGrantsByPlacement(Manifest $manifest): array
    {
        $out = [];
        foreach ($manifest->grants as $grant) {
            $loc = (string) ($grant['locale'] ?? $manifest->locale);
            $nodeId = (string) ($grant['nodeId'] ?? '');
            $locHash = (string) ($grant['locationHash'] ?? '');
            if ($nodeId !== '' && $locHash !== '') {
                $out["{$loc}|{$nodeId}|{$locHash}"] = $grant;
            }
        }

        return $out;
    }

    /**
     * Resolves safe public image metadata for a placement override, or null when
     * no matching pinned + live-permitted grant exists.
     *
     * @param  array<string, mixed>|null  $rawImg
     * @param  array<string, array<string, mixed>>  $grantsByPlacement
     * @return array{src: string, alt: string, width: int, height: int}|null
     */
    public function resolveVisibleImage(
        SiteScope $scope,
        Manifest $manifest,
        string $locale,
        string $nodeId,
        string $instance,
        mixed $rawImg,
        array $grantsByPlacement,
    ): ?array {
        if (! is_array($rawImg) || ! is_string($rawImg['fileRef'] ?? null)) {
            return null;
        }

        $fileRef = $rawImg['fileRef'];
        $locHash = hash('sha256', json_encode([$instance, 'image'], JSON_THROW_ON_ERROR));
        $placementKey = "{$locale}|{$nodeId}|{$locHash}";
        $grantEntry = $grantsByPlacement[$placementKey] ?? null;

        if (
            $grantEntry === null
            || ($grantEntry['fileRef'] ?? null) !== $fileRef
            || ! $this->isGrantLivePermitted($scope, $manifest, $grantEntry)
        ) {
            return null;
        }

        return [
            'src' => sprintf('/media/%s/v%d', $grantEntry['grantId'], (int) $grantEntry['version']),
            'alt' => ($rawImg['decorative'] ?? false) === true ? '' : (string) ($rawImg['alt'] ?? ''),
            'width' => (int) ($grantEntry['width'] ?? 0),
            'height' => (int) ($grantEntry['height'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $grantEntry
     */
    public function isGrantLivePermitted(SiteScope $scope, Manifest $manifest, array $grantEntry): bool
    {
        $grantId = (string) ($grantEntry['grantId'] ?? '');
        $version = (int) ($grantEntry['version'] ?? 1);
        $fileRef = (string) ($grantEntry['fileRef'] ?? '');
        $useId = is_string($grantEntry['useId'] ?? null) ? $grantEntry['useId'] : '';
        $locationHash = (string) ($grantEntry['locationHash'] ?? '');

        if ($grantId === '' || $fileRef === '' || $useId === '' || $locationHash === '') {
            return false;
        }

        $inPinnedManifest = false;
        foreach ($manifest->grants as $mg) {
            if (
                ($mg['grantId'] ?? null) === $grantId
                && (int) ($mg['version'] ?? 0) === $version
                && ($mg['locationHash'] ?? null) === $locationHash
                && ($mg['fileRef'] ?? null) === $fileRef
            ) {
                $inPinnedManifest = true;
                break;
            }
        }
        if (! $inPinnedManifest) {
            return false;
        }

        if (! app()->bound(RestrictionJournal::class) || ! app()->bound(MediaGrantRepository::class)) {
            return false;
        }

        return app(MediaGrantRepository::class)->isPublishedGrantActive(
            scope: $scope,
            grantId: $grantId,
            version: $version,
            fileRef: $fileRef,
            useId: $useId,
            connection: $this->generations->db(),
        );
    }
}
