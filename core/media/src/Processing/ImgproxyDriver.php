<?php

declare(strict_types=1);

namespace CoreX\Media\Processing;

use CoreX\Media\Contracts\ImageProcessor;
use CoreX\Media\Data\ImageProbeResult;
use CoreX\Media\Data\TransformedAsset;
use CoreX\Media\Data\TransformSpec;
use CoreX\Media\Exceptions\MediaProcessingException;
use CoreX\Media\Security\UploadSecurityInspector;

/**
 * Signed-URL builder for external imgproxy (supports asynchronous AVIF / WebP / focal-point gravity).
 */
final readonly class ImgproxyDriver implements ImageProcessor
{
    public function __construct(
        private string $baseUrl,
        private string $keyHex,
        private string $saltHex,
        private UploadSecurityInspector $inspector = new UploadSecurityInspector,
        private int $maxMegapixels = 50,
        private int $maxDimension = 12_000,
        private int $maxChannels = 5,
    ) {}

    public function probe(string $bytes): ImageProbeResult
    {
        return $this->inspector->probeRasterHeader(
            $bytes,
            $this->maxMegapixels,
            $this->maxDimension,
            $this->maxChannels,
        );
    }

    /** @param resource $stream */
    public function transform(mixed $stream, TransformSpec $spec): TransformedAsset
    {
        throw new MediaProcessingException(
            'imgproxy_async_only',
            'ImgproxyDriver generates signed URLs for external async rendering via signUrl().',
            501,
        );
    }

    public function signUrl(string $sourceUrl, TransformSpec $spec): string
    {
        $base = rtrim($this->baseUrl, '/');
        if ($base === '' || $this->keyHex === '' || $this->saltHex === '') {
            throw new MediaProcessingException('imgproxy_unconfigured', 'imgproxy base URL, key, and salt must be configured.', 503);
        }

        $key = hex2bin($this->keyHex);
        $salt = hex2bin($this->saltHex);
        if ($key === false || $salt === false) {
            throw new MediaProcessingException('imgproxy_invalid_key', 'imgproxy key and salt must be valid hex strings.', 500);
        }

        $resize = match ($spec->fit) {
            'cover' => 'fill',
            'contain' => 'fit',
            default => 'auto',
        };
        $height = $spec->height ?? 0;
        $quality = max(30, min(95, $spec->quality));
        $format = strtolower(trim($spec->format));
        $encodedSource = rtrim(strtr(base64_encode($sourceUrl), '+/', '-_'), '=');
        $gravity = sprintf('g:fp:%.4f:%.4f', max(0.0, min(1.0, $spec->focalX)), max(0.0, min(1.0, $spec->focalY)));
        $path = sprintf('/rs:%s:%d:%d:0/%s/q:%d/%s.%s', $resize, $spec->width, $height, $gravity, $quality, $encodedSource, $format);

        $sigRaw = hash_hmac('sha256', $salt.$path, $key, binary: true);
        $signature = rtrim(strtr(base64_encode($sigRaw), '+/', '-_'), '=');

        return $base.'/'.$signature.$path;
    }
}
