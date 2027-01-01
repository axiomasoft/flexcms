<?php

declare(strict_types=1);

namespace Flex\Publication\Queries;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Publication\Data\Manifest;

/**
 * Evaluates live media grant visibility against both the pinned manifest entry
 * and the live RestrictionJournal / MediaGrantRepository on every request
 * (including warm structural cache hits).
 */
final readonly class MediaGrantVisibilityFilter
{
    public function __construct(
        private ?PlacementVisibilityService $visibility = null,
    ) {}

    /**
     * Group by node once so warming N routes never scans all grants N times.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function grantsByNode(Manifest $manifest, string $locale): array
    {
        $out = [];
        foreach ($manifest->placements as $grant) {
            if (! is_array($grant)) {
                continue;
            }
            $loc = (string) ($grant['locale'] ?? $manifest->locale);
            $nodeId = (string) ($grant['nodeId'] ?? '');
            $locHash = (string) ($grant['locationHash'] ?? '');
            if ($loc === $locale && $nodeId !== '' && $locHash !== '') {
                $out[$nodeId]["{$loc}|{$nodeId}|{$locHash}"] = $grant;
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
        ExecutionContext $scope,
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

        $src = sprintf('/media/%s/v%d', $grantEntry['grantId'], (int) $grantEntry['version']);
        $siteHandle = is_string($grantEntry['siteHandle'] ?? null) ? $grantEntry['siteHandle'] : '';
        $shortId = is_string($grantEntry['shortId'] ?? null) ? $grantEntry['shortId'] : '';
        $specHash = is_string($grantEntry['specHash'] ?? null) ? $grantEntry['specHash'] : '';
        $slug = is_string($grantEntry['slug'] ?? null) ? $grantEntry['slug'] : '';
        $ext = is_string($grantEntry['ext'] ?? null) ? $grantEntry['ext'] : 'webp';
        $width = (int) ($grantEntry['width'] ?? 0);

        if ($siteHandle !== '' && $shortId !== '' && $specHash !== '' && $slug !== '') {
            $src = (new MediaUrlBuilder)->publicUrl(
                siteHandle: $siteHandle,
                shortId: $shortId,
                version: max(1, (int) ($grantEntry['version'] ?? 1)),
                specHash: $specHash,
                slug: $slug,
                width: max(1, $width),
                ext: $ext,
            );
        }

        return [
            'src' => $src,
            'alt' => ($rawImg['decorative'] ?? false) === true ? '' : (string) ($rawImg['alt'] ?? ''),
            'width' => $width,
            'height' => (int) ($grantEntry['height'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $grantEntry
     */
    public function isGrantLivePermitted(ExecutionContext $scope, Manifest $manifest, array $grantEntry): bool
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
        foreach ($manifest->placements as $mg) {
            if (! is_array($mg)) {
                continue;
            }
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

        if (! $this->visibility instanceof PlacementVisibilityService) {
            return false;
        }

        return $this->visibility->isPublishedPlacementActive(
            $scope,
            $grantId,
            $version,
            $fileRef,
        );
    }
}
