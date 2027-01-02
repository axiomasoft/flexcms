<?php

declare(strict_types=1);

namespace Flex\Publication\Queries;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Publication\ImageLocation;
use Flex\Media\Publication\PlacementRef;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Publication\Data\Manifest;
use InvalidArgumentException;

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
        string $locale,
        string $nodeId,
        string $instance,
        mixed $rawImg,
        array $grantsByPlacement,
    ): ?array {
        if (! is_array($rawImg) || ! is_string($rawImg['fileRef'] ?? null)) {
            return null;
        }

        $location = new ImageLocation($locale, $instance, 'image');
        $key = "{$locale}|{$nodeId}|{$location->locationHash()}";
        $grant = $grantsByPlacement[$key] ?? null;
        if (! $this->visibility instanceof PlacementVisibilityService || $grant === null
            || ! is_string($grant['grantId'] ?? null) || ! is_int($grant['version'] ?? null)
            || ($grant['fileRef'] ?? null) !== $rawImg['fileRef']
            || ($grant['consumer'] ?? null) !== $nodeId
            || ($grant['instance'] ?? null) !== $instance || ($grant['slot'] ?? null) !== 'image'
            || ($grant['sourceVersion'] ?? null) !== $grant['version']
            || ($grant['useId'] ?? null) !== $location->slotKey($grant['version'])) {
            return null;
        }

        try {
            $ref = new PlacementRef($grant['grantId'], $grant['version']);
        } catch (InvalidArgumentException) {
            return null;
        }
        $live = $this->visibility->publishedImage($scope, $ref)[0] ?? null;
        if ($live === null) {
            return null;
        }
        foreach ($live->toArray() as $field => $value) {
            if (($grant[$field] ?? null) !== $value) {
                return null;
            }
        }

        return [
            'src' => MediaUrlBuilder::placementUrl($scope, $live),
            'alt' => ($rawImg['decorative'] ?? false) === true ? '' : (string) ($rawImg['alt'] ?? ''),
            'width' => $live->width,
            'height' => $live->height,
        ];
    }
}
