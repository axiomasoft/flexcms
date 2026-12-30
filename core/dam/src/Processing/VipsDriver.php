<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Processing;

use FlexCMS\Dam\Contracts\ImageProcessor;
use FlexCMS\Dam\Data\ImageProbeResult;
use FlexCMS\Dam\Data\TransformedAsset;
use FlexCMS\Dam\Data\TransformSpec;
use FlexCMS\Dam\Exceptions\MediaProcessingException;
use FlexCMS\Dam\Security\FpmFfiGuard;
use FlexCMS\Dam\Security\UploadSecurityInspector;
use Symfony\Component\Process\Process;

/**
 * Isolated CLI-only libvips driver.
 * Strictly refuses execution outside CLI/phpdbg (ffi.enable=true is banned in public php-fpm).
 */
final readonly class VipsDriver implements ImageProcessor
{
    public function __construct(
        private string $vipsBinary = 'vips',
        private UploadSecurityInspector $inspector = new UploadSecurityInspector,
        private int $maxMegapixels = 50,
        private int $maxDimension = 12_000,
        private int $maxChannels = 5,
        private ?string $sapiOverride = null,
    ) {
        FpmFfiGuard::assertWorkerCli($this->sapiOverride);
    }

    public function probe(string $bytes): ImageProbeResult
    {
        FpmFfiGuard::assertWorkerCli($this->sapiOverride);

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
        FpmFfiGuard::assertWorkerCli($this->sapiOverride);

        if (! is_resource($stream)) {
            throw new MediaProcessingException('invalid_stream', 'VipsDriver requires a readable stream resource.');
        }

        $bytes = stream_get_contents($stream);
        if (! is_string($bytes) || $bytes === '') {
            throw new MediaProcessingException('empty_stream', 'VipsDriver stream is empty.');
        }

        $this->probe($bytes);

        $tmpIn = tempnam(sys_get_temp_dir(), 'vips-in-');
        if ($tmpIn === false) {
            throw new MediaProcessingException('tmp_failed', 'Unable to allocate temp input file.', 500);
        }
        $ext = match (strtolower($spec->format)) {
            'avif' => 'avif',
            'png' => 'png',
            'jpg', 'jpeg' => 'jpg',
            default => 'webp',
        };
        $tmpOut = $tmpIn.'.'.$ext;

        try {
            file_put_contents($tmpIn, $bytes);
            $cmd = [
                $this->vipsBinary.'thumbnail',
                $tmpIn,
                $tmpOut.'[strip,Q='.max(30, min(95, $spec->quality)).']',
                (string) max(1, $spec->width),
            ];
            if ($spec->height !== null) {
                $cmd[] = '--height';
                $cmd[] = (string) max(1, $spec->height);
            }
            if ($spec->fit === 'cover') {
                $cmd[] = '--crop';
                $cmd[] = 'attention';
            }

            $process = new Process($cmd);
            $process->setTimeout(60);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($tmpOut)) {
                throw new MediaProcessingException(
                    'vips_failed',
                    'vips processing failed: '.trim($process->getErrorOutput()),
                    503,
                );
            }

            $output = file_get_contents($tmpOut);
            if (! is_string($output) || $output === '') {
                throw new MediaProcessingException('vips_empty_output', 'vips produced empty output.', 503);
            }

            $outProbe = $this->probe($output);

            return new TransformedAsset(
                bytes: $output,
                mimeType: $outProbe->mimeType,
                sha256: hash('sha256', $output),
                sizeBytes: strlen($output),
                width: $outProbe->width,
                height: $outProbe->height,
                exifStripped: true,
                iccPreserved: $outProbe->iccProfile !== null,
                specHash: $spec->specHash(),
                focalHash: $spec->focalHash(),
            );
        } finally {
            if (is_file($tmpIn)) {
                @unlink($tmpIn);
            }
            if (is_file($tmpOut)) {
                @unlink($tmpOut);
            }
        }
    }
}
