<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use finfo;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * Server-side MIME type sniffer (magic bytes via `finfo`) and raster image dimension reader.
 * Never trusts client-declared MIME headers alone when inspecting uploaded media.
 */
#[Internal]
final class MimeTypeInspector
{
    private const int SNIFF_BYTES = 16384;

    private const array GENERIC = [
        '',
        'application/octet-stream',
        'inode/x-empty',
    ];

    private const array RASTER_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/bmp',
    ];

    /**
     * Inspect a staged local file path and return canonical detected MIME + optional image dimensions.
     *
     * @return array{mime: string, width: ?int, height: ?int}
     */
    public function inspectFile(string $path, ?string $declaredMime = null): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to inspect staged media file.');
        }

        try {
            $head = fread($handle, self::SNIFF_BYTES);
            if ($head === false) {
                throw new RuntimeException('Unable to read staged media bytes.');
            }
        } finally {
            fclose($handle);
        }

        $detected = $this->detectFromHead($head, $declaredMime);
        [$width, $height] = $this->detectDimensions($path, $detected);

        return [
            'mime' => $detected,
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Sanitize an incoming filename for storage in attachment metadata (strips paths and control chars).
     */
    public function sanitizeFileName(string $raw): string
    {
        $base = basename(str_replace('\\', '/', $raw));
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($base));
        $clean = is_string($clean) ? trim($clean) : '';

        if ($clean === '' || $clean === '.' || $clean === '..') {
            return 'file';
        }

        return mb_substr($clean, 0, 255);
    }

    public function displayNameFromFileName(string $fileName): string
    {
        $stem = pathinfo($fileName, PATHINFO_FILENAME);
        $clean = trim($stem);

        return $clean !== '' ? mb_substr($clean, 0, 255) : mb_substr($fileName, 0, 255);
    }

    private function detectFromHead(string $head, ?string $declaredMime): string
    {
        $normalizedDeclared = $this->normalize($declaredMime);
        $raw = $head !== '' ? (new finfo(FILEINFO_MIME_TYPE))->buffer($head) : false;
        $sniffed = $this->normalize(is_string($raw) ? $raw : null);

        // SVG XML is commonly detected as text/xml or text/plain by libmagic.
        if (in_array($sniffed, ['text/xml', 'application/xml', 'text/plain', 'image/svg+xml'], true)
            && preg_match('/<svg\b/i', $head) === 1) {
            return 'image/svg+xml';
        }

        if (!in_array($sniffed, self::GENERIC, true)) {
            return $sniffed;
        }

        if ($normalizedDeclared !== '' && !in_array($normalizedDeclared, self::GENERIC, true)) {
            return $normalizedDeclared;
        }

        return 'application/octet-stream';
    }

    /** @return array{0: ?int, 1: ?int} */
    private function detectDimensions(string $path, string $mime): array
    {
        if (!in_array($mime, self::RASTER_IMAGE_MIMES, true)) {
            return [null, null];
        }

        $info = @getimagesize($path);
        if (!is_array($info)) {
            return [null, null];
        }

        $width = $info[0];
        $height = $info[1];

        return $width > 0 && $height > 0 ? [$width, $height] : [null, null];
    }

    private function normalize(?string $mime): string
    {
        if ($mime === null) {
            return '';
        }

        $value = strtolower(trim(explode(';', $mime, 2)[0]));

        return $value === 'image/jpg' ? 'image/jpeg' : $value;
    }
}
