<?php

declare(strict_types=1);

namespace Tests\Unit\MediaPublication;

use FlexCMS\MediaPublication\ReadGrantedImage;
use FlexCMS\Sites\Denied;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(ReadGrantedImage::class)]
final class StreamedMediaReadTest extends TestCase
{
    public function test_valid_metadata_passes_without_gd_decode(): void
    {
        $beforeDecodes = ReadGrantedImage::$gdDecodeCount;

        $method = new ReflectionMethod(ReadGrantedImage::class, 'assertValidMetadata');
        $reader = (new \ReflectionClass(ReadGrantedImage::class))->newInstanceWithoutConstructor();

        $grant = (object) [
            'blob_ref' => 'blob-abc-123',
            'sha256' => str_repeat('a', 64),
            'size_bytes' => 2048,
            'mime_type' => 'image/png',
            'width' => 800,
            'height' => 600,
            'version' => 2,
            'grant_id' => 'grant-1',
        ];

        $meta = $method->invoke($reader, $grant);

        self::assertSame([
            'blobRef' => 'blob-abc-123',
            'sha256' => str_repeat('a', 64),
            'sizeBytes' => 2048,
            'mimeType' => 'image/png',
            'version' => 2,
            'grantId' => 'grant-1',
        ], $meta);
        self::assertSame($beforeDecodes, ReadGrantedImage::$gdDecodeCount);
    }

    public function test_rejects_invalid_sha_mime_size_and_oversized_dimensions(): void
    {
        $method = new ReflectionMethod(ReadGrantedImage::class, 'assertValidMetadata');
        $reader = (new \ReflectionClass(ReadGrantedImage::class))->newInstanceWithoutConstructor();

        $base = [
            'blob_ref' => 'blob-1',
            'sha256' => str_repeat('b', 64),
            'size_bytes' => 1024,
            'mime_type' => 'image/jpeg',
            'width' => 640,
            'height' => 480,
            'version' => 1,
            'grant_id' => 'grant-1',
        ];

        $cases = [
            ['sha256' => 'not-a-sha', 'code' => 'integrity'],
            ['mime_type' => 'image/svg+xml', 'code' => 'image_type'],
            ['size_bytes' => ReadGrantedImage::MAX_BYTES + 1, 'code' => 'integrity'],
            ['size_bytes' => 0, 'code' => 'integrity'],
            ['width' => 961, 'height' => 100, 'code' => 'dimensions'],
            ['width' => 0, 'height' => 100, 'code' => 'dimensions'],
        ];

        foreach ($cases as $override) {
            $expectedMessage = $override['code'];
            unset($override['code']);
            $grant = (object) array_replace($base, $override);
            try {
                $method->invoke($reader, $grant);
                self::fail("Expected Denied('{$expectedMessage}') for invalid metadata.");
            } catch (Denied $e) {
                self::assertSame($expectedMessage, $e->getMessage());
                self::assertSame(503, $e->getCode());
            }
        }
    }

    public function test_media_routes_uses_streamed_response_without_gd_decode(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/packages/media-publication/src/MediaRoutes.php');
        self::assertStringContainsString('new StreamedResponse(', $source);
        self::assertStringContainsString('->stream(', $source);
        self::assertStringNotContainsString('imagecreatefromstring(', $source);
    }
}
