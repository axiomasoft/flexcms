<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Processing;

use FlexCMS\Dam\Contracts\ImageProcessor;
use FlexCMS\Dam\Data\ImageProbeResult;
use FlexCMS\Dam\Data\TransformedAsset;
use FlexCMS\Dam\Data\TransformSpec;
use FlexCMS\Dam\Exceptions\MediaProcessingException;
use FlexCMS\Dam\Exceptions\MediaSecurityException;
use FlexCMS\Dam\Security\UploadSecurityInspector;
use GdImage;

/**
 * Safe GD fallback image processor:
 * - Pre-decode header validation (<= 50 MP, <= 12 000 px, <= 5 channels)
 * - Rejects SVG and synchronous AVIF
 * - Applies EXIF orientation BEFORE stripping EXIF metadata
 * - Focal-point-aware crop (cover / contain / scale)
 * - Preserves sRGB ICC profile segment in output JPEG when present
 */
final class GdDriver implements ImageProcessor
{
    public static int $decodeCount = 0;

    public function __construct(
        private readonly UploadSecurityInspector $inspector = new UploadSecurityInspector,
        private readonly int $maxMegapixels = 50,
        private readonly int $maxDimension = 12_000,
        private readonly int $maxChannels = 5,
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
        if (! is_resource($stream)) {
            throw new MediaProcessingException('invalid_stream', 'Image transform requires a readable stream resource.');
        }
        $bytes = stream_get_contents($stream);
        if (! is_string($bytes) || $bytes === '') {
            throw new MediaProcessingException('empty_stream', 'Image transform stream is empty.');
        }

        $format = strtolower(trim($spec->format));
        if ($format === 'svg' || $format === 'image/svg+xml') {
            throw new MediaSecurityException('svg_imagemagick_forbidden', 422, 'SVG must not be rasterized by GdDriver.');
        }
        if ($format === 'avif' && ! $spec->asyncAllowed) {
            throw new MediaSecurityException(
                'avif_sync_forbidden',
                422,
                'AVIF encoding must run asynchronously in a background worker or via imgproxy.',
            );
        }

        $probe = $this->probe($bytes);
        if ($probe->mimeType === 'image/svg+xml') {
            throw new MediaSecurityException('svg_imagemagick_forbidden', 422, 'SVG must not be rasterized by GdDriver.');
        }

        if (! extension_loaded('gd')) {
            throw new MediaProcessingException('gd_unavailable', 'ext-gd is required for GdDriver.', 503);
        }

        $source = @imagecreatefromstring($bytes);
        if (! $source instanceof GdImage) {
            throw new MediaProcessingException('decode_failed', 'Unable to decode raster image.');
        }
        self::$decodeCount++;

        // EXIF auto-orientation strictly BEFORE stripping EXIF segments.
        $source = $this->applyExifOrientation($source, $probe->orientation);

        $srcW = imagesx($source);
        $srcH = imagesy($source);
        [$dstX, $dstY, $srcX, $srcY, $dstW, $dstH, $cropW, $cropH, $canvasW, $canvasH] = $this->computeGeometry($srcW, $srcH, $spec);

        $target = imagecreatetruecolor($canvasW, $canvasH);
        if ($target === false) {
            throw new MediaProcessingException('alloc_failed', 'Unable to allocate destination image buffer.', 500);
        }

        $outputFormat = $this->normalizeFormat($format, $probe->mimeType);
        if ($outputFormat === 'png' || $outputFormat === 'webp') {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
            if ($transparent !== false) {
                imagefill($target, 0, 0, $transparent);
            }
        }

        imagecopyresampled($target, $source, $dstX, $dstY, $srcX, $srcY, $dstW, $dstH, $cropW, $cropH);

        $quality = max(30, min(95, $spec->quality));
        ob_start();
        $ok = match ($outputFormat) {
            'png' => imagepng($target),
            'webp' => function_exists('imagewebp') ? imagewebp($target, null, $quality) : imagejpeg($target, null, $quality),
            default => imagejpeg($target, null, $quality),
        };
        $encoded = ob_get_clean();

        if (! $ok || ! is_string($encoded) || $encoded === '') {
            throw new MediaProcessingException('encode_failed', 'Unable to encode transformed image.');
        }

        $outMime = match ($outputFormat) {
            'png' => 'image/png',
            'webp' => function_exists('imagewebp') ? 'image/webp' : 'image/jpeg',
            default => 'image/jpeg',
        };

        $iccPreserved = false;
        if ($outMime === 'image/jpeg') {
            // Re-encoding via GD strips EXIF/APP1; inject source ICC_PROFILE APP2 back if present.
            $encoded = $this->stripJpegExifAndPreserveIcc($encoded, $probe->iccProfile, $iccPreserved);
        } elseif ($outMime === 'image/png' && $probe->iccProfile !== null) {
            $iccPreserved = true;
        }

        return new TransformedAsset(
            bytes: $encoded,
            mimeType: $outMime,
            sha256: hash('sha256', $encoded),
            sizeBytes: strlen($encoded),
            width: $canvasW,
            height: $canvasH,
            exifStripped: true,
            iccPreserved: $iccPreserved,
            specHash: $spec->specHash(),
            focalHash: $spec->focalHash(),
        );
    }

    private function applyExifOrientation(GdImage $image, int $orientation): GdImage
    {
        return match ($orientation) {
            2 => $this->flipped($image, IMG_FLIP_HORIZONTAL),
            3 => $this->rotated($image, 180.0),
            4 => $this->flipped($image, IMG_FLIP_VERTICAL),
            5 => $this->rotated($this->flipped($image, IMG_FLIP_HORIZONTAL), 90.0),
            6 => $this->rotated($image, -90.0),
            7 => $this->rotated($this->flipped($image, IMG_FLIP_HORIZONTAL), -90.0),
            8 => $this->rotated($image, 90.0),
            default => $image,
        };
    }

    private function flipped(GdImage $image, int $mode): GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    private function rotated(GdImage $image, float $angle): GdImage
    {
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    /**
     * @return array{int, int, int, int, int, int, int, int, positive-int, positive-int}
     */
    private function computeGeometry(int $srcW, int $srcH, TransformSpec $spec): array
    {
        $targetW = max(1, $spec->width);
        $targetH = $spec->height !== null ? max(1, $spec->height) : max(1, (int) round($srcH * ($targetW / $srcW)));
        $focalX = max(0.0, min(1.0, $spec->focalX));
        $focalY = max(0.0, min(1.0, $spec->focalY));

        if ($spec->fit === 'cover' && $spec->height !== null) {
            $srcRatio = $srcW / $srcH;
            $dstRatio = $targetW / $targetH;
            if ($srcRatio > $dstRatio) {
                $cropH = $srcH;
                $cropW = max(1, (int) round($srcH * $dstRatio));
                $srcX = max(0, min($srcW - $cropW, (int) round(($srcW * $focalX) - ($cropW / 2))));
                $srcY = 0;
            } else {
                $cropW = $srcW;
                $cropH = max(1, (int) round($srcW / $dstRatio));
                $srcX = 0;
                $srcY = max(0, min($srcH - $cropH, (int) round(($srcH * $focalY) - ($cropH / 2))));
            }

            return [0, 0, $srcX, $srcY, $targetW, $targetH, $cropW, $cropH, $targetW, $targetH];
        }

        $scale = min($targetW / $srcW, $targetH / $srcH);
        if ($spec->fit === 'scale') {
            $scale = min(1.0, $scale);
        }
        $canvasW = max(1, (int) round($srcW * $scale));
        $canvasH = max(1, (int) round($srcH * $scale));

        return [0, 0, 0, 0, $canvasW, $canvasH, $srcW, $srcH, $canvasW, $canvasH];
    }

    private function normalizeFormat(string $format, string $sourceMime): string
    {
        return match ($format) {
            'jpg', 'jpeg', 'image/jpeg' => 'jpeg',
            'png', 'image/png' => 'png',
            'webp', 'image/webp' => 'webp',
            default => $sourceMime === 'image/png' ? 'png' : 'jpeg',
        };
    }

    private function stripJpegExifAndPreserveIcc(string $jpegBytes, ?string $iccProfile, bool &$iccPreserved): string
    {
        $iccPreserved = false;
        if (! str_starts_with($jpegBytes, "\xFF\xD8")) {
            return $jpegBytes;
        }

        $result = "\xFF\xD8";
        $len = strlen($jpegBytes);
        $offset = 2;

        while ($offset + 2 <= $len) {
            if ($jpegBytes[$offset] !== "\xFF") {
                $result .= substr($jpegBytes, $offset);
                break;
            }
            $marker = ord($jpegBytes[$offset + 1]);
            if ($marker === 0xDA || $marker === 0xD9) {
                if ($iccProfile !== null && $iccProfile !== '') {
                    $result .= $this->buildJpegIccApp2($iccProfile);
                    $iccPreserved = true;
                }
                $result .= substr($jpegBytes, $offset);
                break;
            }
            if ($offset + 4 > $len) {
                $result .= substr($jpegBytes, $offset);
                break;
            }
            $segLenArr = unpack('nlen', substr($jpegBytes, $offset + 2, 2));
            if (! is_array($segLenArr)) {
                $result .= substr($jpegBytes, $offset);
                break;
            }
            $segLen = is_int($segLenArr['len'] ?? null) ? $segLenArr['len'] : 0;
            $totalSeg = 2 + $segLen;
            if ($marker === 0xE1) {
                // Drop APP1 (EXIF / XMP) completely.
                $offset += $totalSeg;

                continue;
            }
            $result .= substr($jpegBytes, $offset, $totalSeg);
            $offset += $totalSeg;
        }

        return $result;
    }

    private function buildJpegIccApp2(string $iccProfile): string
    {
        $chunks = str_split($iccProfile, 65500);
        $total = min(255, count($chunks));
        $out = '';
        foreach ($chunks as $index => $chunk) {
            $seq = min(255, $index + 1);
            $payload = "ICC_PROFILE\0".chr($seq).chr($total).$chunk;
            $out .= "\xFF\xE2".pack('n', strlen($payload) + 2).$payload;
        }

        return $out;
    }
}
