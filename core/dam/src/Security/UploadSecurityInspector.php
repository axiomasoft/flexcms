<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Security;

use FlexCMS\Dam\Data\ImageProbeResult;
use FlexCMS\Dam\Exceptions\MediaSecurityException;

/**
 * Validates uploaded filenames, magic bytes, PHP polyglots, and pre-decode raster header limits.
 */
final class UploadSecurityInspector
{
    /** @var list<string> */
    private const array EXECUTABLE_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
        'sh', 'bash', 'cgi', 'pl', 'py', 'rb', 'exe', 'bat', 'cmd', 'js', 'html', 'htm',
    ];

    public function assertSafeFilename(string $originalName): void
    {
        if ($originalName === ''
            || str_contains($originalName, "\0")
            || str_contains($originalName, '/')
            || str_contains($originalName, '\\')
            || str_contains($originalName, '..')
        ) {
            throw new MediaSecurityException('invalid_filename', 422, 'Upload filename is invalid.');
        }

        $parts = explode('.', strtolower($originalName));
        if (count($parts) >= 2) {
            // Inspect every extension segment (catches shell.php.jpg, payload.phtml.png, etc.).
            array_shift($parts);
            foreach ($parts as $ext) {
                if (in_array($ext, self::EXECUTABLE_EXTENSIONS, true)) {
                    throw new MediaSecurityException(
                        'polyglot_detected',
                        422,
                        "Executable extension '{$ext}' is forbidden in uploaded filenames.",
                    );
                }
            }
        }
    }

    public function detectMimeType(string $bytes, ?string $declaredMimeType = null): string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'image/gif';
        }
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (strlen($bytes) >= 12 && substr($bytes, 4, 4) === 'ftyp') {
            $brand = substr($bytes, 8, 4);
            if (in_array($brand, ['avif', 'avis', 'mif1'], true)) {
                return 'image/avif';
            }
        }
        if (str_starts_with($bytes, '%PDF-')) {
            return 'application/pdf';
        }

        $trimmed = ltrim($bytes, "\xEF\xBB\xBF\x09\x0A\x0D\x20");
        if (preg_match('/^(<\?xml\b[^>]*>\s*)?(<!\s*DOCTYPE\s+svg\b|<svg\b)/is', $trimmed) === 1) {
            return SvgSanitizer::MIME_TYPE;
        }

        if ($declaredMimeType !== null && strtolower(trim($declaredMimeType)) === SvgSanitizer::MIME_TYPE) {
            return SvgSanitizer::MIME_TYPE;
        }

        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_buffer($finfo, $bytes);
                finfo_close($finfo);
                if (is_string($detected) && $detected !== '') {
                    return strtolower($detected);
                }
            }
        }

        return 'application/octet-stream';
    }

    public function assertNotPolyglot(string $bytes, string $mimeType): void
    {
        if ($mimeType === SvgSanitizer::MIME_TYPE) {
            if (preg_match('/<\?(?:php|=)/i', $bytes) === 1) {
                throw new MediaSecurityException('polyglot_detected', 422, 'PHP tags are forbidden in SVG uploads.');
            }

            return;
        }

        $head = substr($bytes, 0, 4096);
        if (preg_match('/<\?(?:php|=)|<script\b|^#!/i', $head) === 1) {
            throw new MediaSecurityException('polyglot_detected', 422, 'Executable script signature detected in upload payload.');
        }

        if (str_starts_with($mimeType, 'image/') && preg_match('/<\?(?:php|=)/i', $bytes) === 1) {
            throw new MediaSecurityException('polyglot_detected', 422, 'Embedded PHP payload detected in image upload.');
        }

        if ($mimeType === 'image/jpeg' && ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            throw new MediaSecurityException('invalid_mime', 422, 'JPEG magic bytes mismatch.');
        }
        if ($mimeType === 'image/png' && ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            throw new MediaSecurityException('invalid_mime', 422, 'PNG magic bytes mismatch.');
        }
        if ($mimeType === 'image/gif' && ! (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'))) {
            throw new MediaSecurityException('invalid_mime', 422, 'GIF magic bytes mismatch.');
        }
        if ($mimeType === 'image/webp' && ! (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP')) {
            throw new MediaSecurityException('invalid_mime', 422, 'WebP magic bytes mismatch.');
        }
        if ($mimeType === 'application/pdf' && ! str_starts_with($bytes, '%PDF-')) {
            throw new MediaSecurityException('invalid_mime', 422, 'PDF magic bytes mismatch.');
        }
    }

    /**
     * Pre-decode raster header probe (never decodes pixel buffers!).
     * Enforces maxMegapixels, maxDimension, and maxChannels.
     */
    public function probeRasterHeader(
        string $bytes,
        int $maxMegapixels = 50,
        int $maxDimension = 12_000,
        int $maxChannels = 5,
    ): ImageProbeResult {
        $mime = $this->detectMimeType($bytes);
        $result = match ($mime) {
            'image/png' => $this->probePngHeader($bytes),
            'image/jpeg' => $this->probeJpegHeader($bytes),
            'image/gif' => $this->probeGifHeader($bytes),
            'image/webp' => $this->probeWebpHeader($bytes),
            default => null,
        };

        if (! $result instanceof ImageProbeResult) {
            $info = @getimagesizefromstring($bytes);
            if ($info === false) {
                throw new MediaSecurityException('invalid_image', 422, 'Unable to read raster image header.');
            }
            $channels = isset($info['channels']) ? $info['channels'] : 3;
            $result = new ImageProbeResult(
                mimeType: $info['mime'] !== '' ? $info['mime'] : $mime,
                width: $info[0],
                height: $info[1],
                channels: $channels,
            );
        }

        $maxPixels = $maxMegapixels * 1_000_000;
        if ($result->width < 1 || $result->height < 1) {
            throw new MediaSecurityException('invalid_image', 422, 'Image dimensions must be positive.');
        }
        if ($result->width > $maxDimension || $result->height > $maxDimension) {
            throw new MediaSecurityException(
                'pixel_bomb',
                422,
                sprintf('Image dimension %dx%d exceeds limit %dpx.', $result->width, $result->height, $maxDimension),
            );
        }
        if ($result->width > intdiv($maxPixels, $result->height)) {
            throw new MediaSecurityException(
                'pixel_bomb',
                422,
                sprintf('Image size %dx%d exceeds %d MP limit.', $result->width, $result->height, $maxMegapixels),
            );
        }
        if ($result->channels > $maxChannels) {
            throw new MediaSecurityException(
                'pixel_bomb',
                422,
                sprintf('Image channel count %d exceeds limit %d.', $result->channels, $maxChannels),
            );
        }

        return $result;
    }

    private function probePngHeader(string $bytes): ?ImageProbeResult
    {
        if (strlen($bytes) < 29 || substr($bytes, 12, 4) !== 'IHDR') {
            return null;
        }

        $unpacked = unpack('Nwidth/Nheight/CbitDepth/CcolorType', substr($bytes, 16, 10));
        if (! is_array($unpacked)) {
            return null;
        }

        $width = self::intVal($unpacked['width'] ?? null);
        $height = self::intVal($unpacked['height'] ?? null);
        $colorType = self::intVal($unpacked['colorType'] ?? null);
        $channels = match ($colorType) {
            0 => 1, // Grayscale
            2 => 3, // RGB
            3 => 3, // Indexed
            4 => 2, // Grayscale + Alpha
            6 => 4, // RGBA
            default => 6, // Unknown -> exceed safe default
        };

        $icc = $this->extractPngIccProfile($bytes);

        return new ImageProbeResult(
            mimeType: 'image/png',
            width: $width,
            height: $height,
            channels: $channels,
            orientation: 1,
            hasExif: str_contains($bytes, 'eXIf'),
            iccProfile: $icc,
        );
    }

    private function extractPngIccProfile(string $bytes): ?string
    {
        $len = strlen($bytes);
        $offset = 8;
        while ($offset + 12 <= $len) {
            $chunk = unpack('Nlen/a4type', substr($bytes, $offset, 8));
            if (! is_array($chunk)) {
                break;
            }
            $chunkLen = self::intVal($chunk['len'] ?? null);
            $chunkType = is_string($chunk['type'] ?? null) ? $chunk['type'] : '';
            if ($chunkType === 'IDAT' || $chunkType === 'IEND') {
                break;
            }
            if ($chunkType === 'iCCP' && $offset + 8 + $chunkLen <= $len) {
                return substr($bytes, $offset + 8, $chunkLen);
            }
            $offset += 12 + $chunkLen;
        }

        return null;
    }

    private function probeJpegHeader(string $bytes): ?ImageProbeResult
    {
        $len = strlen($bytes);
        if ($len < 4 || ! str_starts_with($bytes, "\xFF\xD8")) {
            return null;
        }

        $offset = 2;
        $width = 0;
        $height = 0;
        $channels = 3;
        $orientation = 1;
        $hasExif = false;
        $iccParts = [];

        while ($offset + 4 <= $len) {
            if ($bytes[$offset] !== "\xFF") {
                break;
            }
            while ($offset < $len && $bytes[$offset] === "\xFF") {
                $offset++;
            }
            if ($offset >= $len) {
                break;
            }
            $marker = ord($bytes[$offset]);
            $offset++;

            // Standalone markers / SOS / EOI.
            if ($marker === 0xD9 || $marker === 0xDA) {
                break;
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }
            if ($offset + 2 > $len) {
                break;
            }
            $segLenArr = unpack('nlen', substr($bytes, $offset, 2));
            if (! is_array($segLenArr)) {
                break;
            }
            $segLen = self::intVal($segLenArr['len'] ?? null);
            if ($segLen < 2 || $offset + $segLen > $len) {
                break;
            }
            $payload = substr($bytes, $offset + 2, $segLen - 2);

            if ($marker === 0xE1 && str_starts_with($payload, "Exif\0\0")) {
                $hasExif = true;
                $parsed = $this->parseExifOrientation(substr($payload, 6));
                if ($parsed !== null) {
                    $orientation = $parsed;
                }
            } elseif ($marker === 0xE2 && str_starts_with($payload, "ICC_PROFILE\0") && strlen($payload) > 14) {
                $seq = ord($payload[12]);
                $iccParts[$seq] = substr($payload, 14);
            } elseif ($marker >= 0xC0 && $marker <= 0xCF && ! in_array($marker, [0xC4, 0xC8, 0xCC], true) && strlen($payload) >= 6) {
                $sof = unpack('Cprecision/nheight/nwidth/Ccomponents', substr($payload, 0, 6));
                if (is_array($sof)) {
                    $height = self::intVal($sof['height'] ?? null);
                    $width = self::intVal($sof['width'] ?? null);
                    $channels = self::intVal($sof['components'] ?? null);
                }
            }

            $offset += $segLen;
        }

        if ($width < 1 || $height < 1) {
            return null;
        }

        $icc = null;
        if ($iccParts !== []) {
            ksort($iccParts, SORT_NUMERIC);
            $icc = implode('', $iccParts);
        }

        return new ImageProbeResult(
            mimeType: 'image/jpeg',
            width: $width,
            height: $height,
            channels: $channels,
            orientation: $orientation,
            hasExif: $hasExif,
            iccProfile: $icc,
        );
    }

    private function parseExifOrientation(string $tiff): ?int
    {
        $len = strlen($tiff);
        if ($len < 8) {
            return null;
        }
        $endian = substr($tiff, 0, 2);
        if ($endian === 'II') {
            $shortFmt = 'v';
            $longFmt = 'V';
        } elseif ($endian === 'MM') {
            $shortFmt = 'n';
            $longFmt = 'N';
        } else {
            return null;
        }

        $ifdArr = unpack($longFmt.'offset', substr($tiff, 4, 4));
        if (! is_array($ifdArr)) {
            return null;
        }
        $ifdOffset = self::intVal($ifdArr['offset'] ?? null);
        if ($ifdOffset + 2 > $len) {
            return null;
        }
        $countArr = unpack($shortFmt.'count', substr($tiff, $ifdOffset, 2));
        if (! is_array($countArr)) {
            return null;
        }
        $entryCount = self::intVal($countArr['count'] ?? null);
        $entryBase = $ifdOffset + 2;

        for ($i = 0; $i < $entryCount; $i++) {
            $pos = $entryBase + ($i * 12);
            if ($pos + 12 > $len) {
                break;
            }
            $tagArr = unpack($shortFmt.'tag', substr($tiff, $pos, 2));
            if (! is_array($tagArr)) {
                break;
            }
            if (self::intVal($tagArr['tag'] ?? null) === 0x0112) {
                $valArr = unpack($shortFmt.'val', substr($tiff, $pos + 8, 2));
                if (is_array($valArr)) {
                    $val = self::intVal($valArr['val'] ?? null);

                    return ($val >= 1 && $val <= 8) ? $val : 1;
                }
            }
        }

        return null;
    }

    private function probeGifHeader(string $bytes): ?ImageProbeResult
    {
        if (strlen($bytes) < 10) {
            return null;
        }
        $dim = unpack('vwidth/vheight', substr($bytes, 6, 4));
        if (! is_array($dim)) {
            return null;
        }

        return new ImageProbeResult(
            mimeType: 'image/gif',
            width: self::intVal($dim['width'] ?? null),
            height: self::intVal($dim['height'] ?? null),
            channels: 3,
        );
    }

    private function probeWebpHeader(string $bytes): ?ImageProbeResult
    {
        if (strlen($bytes) < 30 || substr($bytes, 8, 4) !== 'WEBP') {
            return null;
        }

        $fourcc = substr($bytes, 12, 4);
        if ($fourcc === 'VP8X') {
            $w = 1 + ord($bytes[24]) + (ord($bytes[25]) << 8) + (ord($bytes[26]) << 16);
            $h = 1 + ord($bytes[27]) + (ord($bytes[28]) << 8) + (ord($bytes[29]) << 16);
            $hasAlpha = (ord($bytes[20]) & 0x10) !== 0;

            return new ImageProbeResult('image/webp', $w, $h, $hasAlpha ? 4 : 3);
        }
        if ($fourcc === 'VP8L') {
            $bitsArr = unpack('Vbits', substr($bytes, 21, 4));
            if (! is_array($bitsArr)) {
                return null;
            }
            $bits = self::intVal($bitsArr['bits'] ?? null);
            $w = 1 + ($bits & 0x3FFF);
            $h = 1 + (($bits >> 14) & 0x3FFF);

            return new ImageProbeResult('image/webp', $w, $h, 4);
        }
        if ($fourcc === 'VP8 ') {
            $dim = unpack('vwidth/vheight', substr($bytes, 26, 4));
            if (! is_array($dim)) {
                return null;
            }

            return new ImageProbeResult('image/webp', self::intVal($dim['width'] ?? null) & 0x3FFF, self::intVal($dim['height'] ?? null) & 0x3FFF, 3);
        }

        return null;
    }

    private static function intVal(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
