<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use GdImage;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Conversions\ConversionDriver;
use Vaulter\Media\Enums\Conversions\ConversionFit;
use Vaulter\Media\Enums\Conversions\ImageFormat;
use Vaulter\Media\Exceptions\Attachments\MediaConversionException;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Zero-dependency PHP GD {@see ConversionDriver} with focal-point-aware crop/cover/contain/scale,
 * WebP/JPEG/PNG/AVIF output encoding, and pixel/byte bounds against decompression bombs.
 */
#[Api(since: '1.0')]
final readonly class GdConversionDriver implements ConversionDriver
{
    private const array SUPPORTED_INPUT_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
    ];

    #[Internal]
    public function __construct(private MediaOptions $mediaOptions) {}

    public function supports(string $sourceMimeType, ConversionSpec $spec): bool
    {
        if (!$this->isGdAvailable()) {
            return false;
        }

        if (!in_array(strtolower($sourceMimeType), self::SUPPORTED_INPUT_MIMES, true)) {
            return false;
        }

        return $this->supportsOutputFormat($this->resolveOutputFormat($sourceMimeType, $spec->outputFormat()));
    }

    public function convert(
        mixed $sourceStream,
        string $sourceMimeType,
        ConversionSpec $spec,
        ?FocalPoint $focalPoint = null,
    ): ConvertedOutput {
        if (!$this->isGdAvailable()) {
            throw MediaConversionException::failed($spec->name(), 'The PHP GD extension is not available.');
        }

        $maxBytes = $this->mediaOptions->conversions->maxSourceBytes;
        $bytes = stream_get_contents($sourceStream, $maxBytes + 1);
        if (!is_string($bytes) || $bytes === '') {
            throw MediaConversionException::failed($spec->name(), 'Unable to read source image bytes.');
        }
        if (strlen($bytes) > $maxBytes) {
            throw MediaConversionException::failed($spec->name(), 'Source image exceeds maximum conversion byte limit.');
        }

        $info = @getimagesizefromstring($bytes);
        if (!is_array($info)) {
            throw MediaConversionException::failed($spec->name(), 'Source bytes are not a readable raster image.');
        }

        $srcW = $info[0];
        $srcH = $info[1];
        $maxPixels = $this->mediaOptions->conversions->maxSourcePixels;
        if ($srcW < 1 || $srcH < 1 || ($srcW * $srcH) > $maxPixels) {
            throw MediaConversionException::failed($spec->name(), 'Source image dimensions exceed configured pixel limit.');
        }

        $source = @imagecreatefromstring($bytes);
        if (!$source instanceof GdImage) {
            throw MediaConversionException::failed($spec->name(), 'GD could not decode the source image.');
        }

        $format = $this->resolveOutputFormat($sourceMimeType, $spec->outputFormat());
        if (!$this->supportsOutputFormat($format)) {
            throw MediaConversionException::failed($spec->name(), sprintf('GD does not support output format [%s].', $format->value));
        }

        [$srcX, $srcY, $cropW, $cropH, $dstW, $dstH] = $this->computeGeometry(
            srcW: $srcW,
            srcH: $srcH,
            targetW: $spec->targetWidth(),
            targetH: $spec->targetHeight(),
            fit: $spec->fitMode(),
            focal: $focalPoint ?? FocalPoint::center(),
        );

        $canvas = imagecreatetruecolor($dstW, $dstH);
        if (!$canvas instanceof GdImage) {
            throw MediaConversionException::failed($spec->name(), 'Unable to allocate target image canvas.');
        }

        if ($format === ImageFormat::Jpeg) {
            $white = imagecolorallocate($canvas, 255, 255, 255);
            if ($white !== false) {
                imagefilledrectangle($canvas, 0, 0, $dstW, $dstH, $white);
            }
        } else {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            if ($transparent !== false) {
                imagefilledrectangle($canvas, 0, 0, $dstW, $dstH, $transparent);
            }
        }

        imagecopyresampled($canvas, $source, 0, 0, $srcX, $srcY, $dstW, $dstH, $cropW, $cropH);

        $outputStream = fopen('php://temp', 'w+b');
        if ($outputStream === false) {
            throw MediaConversionException::failed($spec->name(), 'Unable to allocate temporary output buffer.');
        }

        try {
            $encoded = $this->encode($canvas, $format, $spec->qualityValue(), $outputStream);
            if (!$encoded) {
                throw MediaConversionException::failed($spec->name(), sprintf('GD encoding failed for format [%s].', $format->value));
            }
            rewind($outputStream);
        } catch (Throwable $exception) {
            fclose($outputStream);

            throw $exception instanceof MediaConversionException
                ? $exception
                : MediaConversionException::failed($spec->name(), $exception->getMessage(), $exception);
        }

        return new ConvertedOutput(
            stream: $outputStream,
            mimeType: $format->mimeType($sourceMimeType),
            width: $dstW,
            height: $dstH,
        );
    }

    /**
     * @param  int<1, max>                                                           $srcW
     * @param  int<1, max>                                                           $srcH
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int<1, max>, 5: int<1, max>}
     */
    private function computeGeometry(
        int $srcW,
        int $srcH,
        ?int $targetW,
        ?int $targetH,
        ConversionFit $fit,
        FocalPoint $focal,
    ): array {
        if ($targetW === null && $targetH === null) {
            return [0, 0, $srcW, $srcH, $srcW, $srcH];
        }

        if ($fit === ConversionFit::Scale) {
            if ($targetW === null) {
                $dstH = max(1, $targetH);
                $dstW = max(1, (int) round($srcW * ($dstH / $srcH)));
            } elseif ($targetH === null) {
                $dstW = max(1, $targetW);
                $dstH = max(1, (int) round($srcH * ($dstW / $srcW)));
            } else {
                $dstW = max(1, $targetW);
                $dstH = max(1, $targetH);
            }

            return [0, 0, $srcW, $srcH, $dstW, $dstH];
        }

        if ($fit === ConversionFit::Contain || $targetW === null || $targetH === null) {
            $scaleW = $targetW !== null ? $targetW / $srcW : 1.0;
            $scaleH = $targetH !== null ? $targetH / $srcH : 1.0;
            $scale = min(1.0, $scaleW, $scaleH);
            $dstW = max(1, (int) round($srcW * $scale));
            $dstH = max(1, (int) round($srcH * $scale));

            return [0, 0, $srcW, $srcH, $dstW, $dstH];
        }

        // Cover / Crop: preserve aspect ratio by cropping source around the focal point.
        $dstW = max(1, $targetW);
        $dstH = max(1, $targetH);
        $targetRatio = $dstW / $dstH;
        $sourceRatio = $srcW / $srcH;

        if ($sourceRatio > $targetRatio) {
            $cropH = $srcH;
            $cropW = max(1, min($srcW, (int) round($srcH * $targetRatio)));
            $srcX = (int) round(max(0.0, min((float) ($srcW - $cropW), ($focal->x * $srcW) - ($cropW / 2.0))));
            $srcY = 0;
        } else {
            $cropW = $srcW;
            $cropH = max(1, min($srcH, (int) round($srcW / $targetRatio)));
            $srcX = 0;
            $srcY = (int) round(max(0.0, min((float) ($srcH - $cropH), ($focal->y * $srcH) - ($cropH / 2.0))));
        }

        return [$srcX, $srcY, $cropW, $cropH, $dstW, $dstH];
    }

    private function resolveOutputFormat(string $sourceMime, ImageFormat $requested): ImageFormat
    {
        if ($requested !== ImageFormat::Original) {
            return $requested;
        }

        return match (strtolower($sourceMime)) {
            'image/jpeg' => ImageFormat::Jpeg,
            'image/webp' => ImageFormat::Webp,
            'image/avif' => ImageFormat::Avif,
            default => ImageFormat::Png,
        };
    }

    private function isGdAvailable(): bool
    {
        return extension_loaded('gd');
    }

    private function supportsOutputFormat(ImageFormat $format): bool
    {
        if (!$this->isGdAvailable()) {
            return false;
        }

        $info = gd_info();

        return match ($format) {
            ImageFormat::Jpeg => (bool) ($info['JPEG Support'] ?? false),
            ImageFormat::Png => (bool) ($info['PNG Support'] ?? false),
            ImageFormat::Webp => (bool) ($info['WebP Support'] ?? false),
            ImageFormat::Avif => (bool) ($info['AVIF Support'] ?? false),
            ImageFormat::Original => true,
        };
    }

    /** @param resource $output */
    private function encode(GdImage $canvas, ImageFormat $format, int $quality, mixed $output): bool
    {
        return match ($format) {
            ImageFormat::Jpeg => imagejpeg($canvas, $output, $quality),
            ImageFormat::Png => imagepng($canvas, $output, (int) round((100 - $quality) * 9 / 100)),
            ImageFormat::Webp => imagewebp($canvas, $output, $quality),
            ImageFormat::Avif => imageavif($canvas, $output, $quality),
            ImageFormat::Original => imagepng($canvas, $output),
        };
    }
}
