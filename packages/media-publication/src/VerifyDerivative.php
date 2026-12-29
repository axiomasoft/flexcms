<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\Sites\Denied;

final class VerifyDerivative
{
    /** One private, bounded in-memory buffer. Never reopen storage to construct a response. */
    public static function handle(mixed $stream, string $sha, int $size, string $mime, ?int $width, ?int $height): string
    {
        if (! is_resource($stream)) {
            throw new Denied('storage', 503);
        }
        try {
            $bytes = stream_get_contents($stream, 2097153);
            if (! is_string($bytes) || ! feof($stream) || strlen($bytes) !== $size || $size > 2097152
                || ! hash_equals($sha, hash('sha256', $bytes))) {
                throw new Denied('integrity', 503);
            }
            if (self::image($bytes, true) !== [$mime, $width, $height]) {
                throw new Denied('dimensions', 503);
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    /** @return array{string, int, int} */
    public static function image(string $bytes, bool $output): array
    {
        $status = $output ? 503 : 422;
        if ($bytes === '' || strlen($bytes) > ($output ? 2097152 : 5242880)) {
            throw new Denied('image_size', $status);
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new Denied('image_type', $status);
        }
        [$w, $h] = $info;
        if ($w < 1 || $h < 1 || $w > intdiv(8000000, $h) || ($output && max($w, $h) > 960)) {
            throw new Denied('image_dimensions', $status);
        }
        $valid = match ($info['mime']) {
            'image/jpeg' => Internal\ImageContainer::jpeg($bytes, $output),
            'image/png' => Internal\ImageContainer::png($bytes, $output),
            'image/webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
            'image/gif' => str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'),
        };
        if (! $valid) {
            throw new Denied('image_metadata', $status);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false || imagesx($image) !== $w || imagesy($image) !== $h) {
            throw new Denied('image_decode', $status);
        }

        return [$info['mime'], $w, $h];
    }
}
