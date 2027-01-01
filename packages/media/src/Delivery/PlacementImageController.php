<?php

declare(strict_types=1);

namespace Flex\Media\Delivery;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\StaffPrincipal;
use Flex\Dam\Contracts\ImageProcessor;
use Flex\Dam\Data\TransformedAsset;
use Flex\Dam\Data\TransformSpec;
use Flex\Dam\Exceptions\MediaNotFoundException;
use Flex\Dam\Exceptions\MediaProcessingException;
use Flex\Dam\Exceptions\MediaRevokedException;
use Flex\Dam\Exceptions\MediaSecurityException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Publication\PlacementRef;
use Flex\Media\Publication\PlacementVisibilityService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

final readonly class PlacementImageController
{
    private const array HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private PlacementVisibilityService $visibility,
        private ImageProcessor $processor,
    ) {}

    public function __invoke(Request $request, string $placement, string $version): Response
    {
        $scope = $request->attributes->get(ExecutionContext::class);
        if (! $scope instanceof ExecutionContext) {
            return new Response('', 404, self::HEADERS);
        }

        try {
            $ref = new PlacementRef($placement, (int) $version);
            $source = $this->visibility->publishedImage($scope, $ref);
            if ($source === null) {
                return new Response('', 404, self::HEADERS);
            }
            [$receipt, $bytes] = $source;
            if (! hash_equals(MediaUrlBuilder::placementUrl($scope, $receipt), $request->getPathInfo())) {
                return new Response('', 404, self::HEADERS);
            }

            $image = $this->webp($bytes, min(1600, max($receipt->width, $receipt->height)));

            // Recheck after potentially slow decoding, before committing any response bytes.
            if (! $receipt->equals($this->visibility->requirePlacement($scope, $ref, published: true))) {
                return new Response('', 404, self::HEADERS);
            }

            return new Response($image->bytes, 200, [...self::HEADERS, 'Content-Type' => $image->mimeType]);
        } catch (MediaNotFoundException|MediaRevokedException|InvalidArgumentException) {
            return new Response('', 404, self::HEADERS);
        } catch (MediaProcessingException|MediaSecurityException) {
            return new Response('', 503, self::HEADERS);
        }
    }

    public function preview(Request $request, AccessChecker $access, string $file): Response
    {
        $scope = $request->attributes->get(ExecutionContext::class);
        $viewer = $request->user();
        if (! $scope instanceof ExecutionContext || $scope->scope->scopeType !== 'site'
            || ! $viewer instanceof StaffPrincipal || ! $this->mayPreview($scope, $viewer, $access)) {
            return new Response('', 403, self::HEADERS);
        }

        try {
            [$asset, $bytes] = $this->visibility->previewImage($scope, $file);
            if (! hash_equals(MediaUrlBuilder::previewUrl($scope, $asset), $request->getPathInfo())) {
                return new Response('', 404, self::HEADERS);
            }
            $image = $this->webp($bytes, min(400, max((int) $asset->width, (int) $asset->height)));
            [$current] = $this->visibility->previewImage($scope, $file);
            if (! hash_equals(MediaUrlBuilder::previewUrl($scope, $current), $request->getPathInfo())
                || ! $this->mayPreview($scope, $viewer, $access)) {
                return new Response('', 404, self::HEADERS);
            }

            return new Response($image->bytes, 200, [...self::HEADERS, 'Content-Type' => $image->mimeType]);
        } catch (MediaNotFoundException|MediaRevokedException|InvalidArgumentException) {
            return new Response('', 404, self::HEADERS);
        } catch (MediaProcessingException|MediaSecurityException) {
            return new Response('', 503, self::HEADERS);
        }
    }

    /** @phpstan-impure Staff grants can change while decoding. */
    private function mayPreview(ExecutionContext $scope, StaffPrincipal $viewer, AccessChecker $access): bool
    {
        return $viewer->mayAct() && $viewer->belongsToInstallation($scope->installationId)
            && $access->allowed($viewer, 'media.asset', 'read');
    }

    private function webp(string $bytes, int $limit): TransformedAsset
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new MediaProcessingException('stream_unavailable');
        }
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
                throw new MediaProcessingException('stream_unavailable');
            }
            $image = $this->processor->transform($stream, new TransformSpec($limit, $limit, fit: 'scale', format: 'webp'));
        } finally {
            fclose($stream);
        }
        if ($image->mimeType !== 'image/webp' || max($image->width, $image->height) > $limit) {
            throw new MediaProcessingException('unexpected_derivative');
        }

        return $image;
    }
}
