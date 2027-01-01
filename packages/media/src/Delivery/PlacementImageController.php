<?php

declare(strict_types=1);

namespace Flex\Media\Delivery;

use Flex\Dam\Contracts\ImageProcessor;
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

            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                return new Response('', 503, self::HEADERS);
            }
            try {
                if (fwrite($stream, $bytes) !== $receipt->sizeBytes || ! rewind($stream)) {
                    return new Response('', 503, self::HEADERS);
                }
                $limit = min(1600, max($receipt->width, $receipt->height));
                $image = $this->processor->transform($stream, new TransformSpec($limit, $limit, fit: 'scale', format: 'webp'));
            } finally {
                fclose($stream);
            }

            // Recheck after potentially slow decoding, before committing any response bytes.
            if ($image->mimeType !== 'image/webp' || max($image->width, $image->height) > $limit
                || ! $receipt->equals($this->visibility->requirePlacement($scope, $ref, published: true))) {
                return new Response('', 404, self::HEADERS);
            }

            return new Response($image->bytes, 200, [...self::HEADERS, 'Content-Type' => $image->mimeType]);
        } catch (MediaNotFoundException|MediaRevokedException|InvalidArgumentException) {
            return new Response('', 404, self::HEADERS);
        } catch (MediaProcessingException|MediaSecurityException) {
            return new Response('', 503, self::HEADERS);
        }
    }
}
