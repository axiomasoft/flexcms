<?php

declare(strict_types=1);

namespace Tests\Unit\Media;

use Flex\Access\Contracts\AccessChecker;
use Flex\Dam\Contracts\ImageProcessor;
use Flex\Dam\Data\TransformSpec;
use Flex\Dam\Exceptions\MediaSecurityException;
use Flex\Dam\MediaServiceProvider;
use Flex\Dam\Processing\GdDriver;
use Flex\Dam\Processing\ImgproxyDriver;
use Flex\Dam\Processing\VipsDriver;
use Flex\Dam\Security\FpmFfiGuard;
use Flex\Dam\Security\SvgSanitizer;
use Flex\Dam\Security\UploadSecurityInspector;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\TestCase;
use Vaulter\Media\Content\ClamAvContentScanner;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\MediaModule as VaulterMediaModule;

final class MediaSecurityUploadTest extends TestCase
{
    public function test_svg_xxe_blocked_before_xml_parsing(): void
    {
        $vector = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/media-asset-and-tombstone.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($vector);
        /** @var array{svgSecurityRejected: list<string>} $vector */
        $xxeSvg = $vector['svgSecurityRejected'][0];

        $sanitizer = new SvgSanitizer;
        foreach ([
            $xxeSvg,
            "\xEF\xBB\xBF<!DOCTYPE svg [<!ENTITY x SYSTEM \"file:///etc/passwd\">]><svg>&x;</svg>",
            '<svg><!ENTITY a "b"></svg>',
            "<svg>\0</svg>",
        ] as $payload) {
            try {
                $sanitizer->sanitize($payload, hasUploadSvgPermission: true);
                self::fail('Expected XXE/DOCTYPE SVG payload to be rejected before XML parsing.');
            } catch (MediaSecurityException $e) {
                self::assertSame('svg_xxe_blocked', $e->reason);
                self::assertSame(422, $e->statusCode);
            }
        }
    }

    public function test_svg_script_and_dangerous_elements_sanitized(): void
    {
        $vector = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/media-asset-and-tombstone.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($vector);
        /** @var array{svgSecurityRejected: list<string>} $vector */
        $scriptSvg = $vector['svgSecurityRejected'][1];

        $sanitizer = new SvgSanitizer;
        $cleanScript = $sanitizer->sanitize($scriptSvg, hasUploadSvgPermission: true);
        self::assertStringNotContainsStringIgnoringCase('<script', $cleanScript);
        self::assertStringNotContainsStringIgnoringCase('alert(1)', $cleanScript);

        $complex = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" onload="alert(1)">'
            .'<style>body{background:red}</style>'
            .'<foreignObject><div xmlns="http://www.w3.org/1999/xhtml">bad</div></foreignObject>'
            .'<a href="javascript:alert(2)" xlink:href="https://evil.example/x" download="bad.html">'
            .'<rect width="10" height="10" onclick="evil()"/>'
            .'</a></svg>';
        $cleaned = $sanitizer->sanitize($complex, hasUploadSvgPermission: true);

        self::assertStringNotContainsStringIgnoringCase('<style', $cleaned);
        self::assertStringNotContainsStringIgnoringCase('<foreignObject', $cleaned);
        self::assertStringNotContainsStringIgnoringCase('onload', $cleaned);
        self::assertStringNotContainsStringIgnoringCase('onclick', $cleaned);
        self::assertStringNotContainsStringIgnoringCase('javascript:', $cleaned);
        self::assertStringNotContainsStringIgnoringCase('download=', $cleaned);
        self::assertStringNotContainsStringIgnoringCase('evil.example', $cleaned);
        self::assertSame("default-src 'none'; style-src 'unsafe-inline'; sandbox", SvgSanitizer::CSP_HEADER);
    }

    public function test_svg_permission_and_imagemagick_ban(): void
    {
        $sanitizer = new SvgSanitizer;
        $safeSvg = '<svg xmlns="http://www.w3.org/2000/svg"><circle cx="5" cy="5" r="4"/></svg>';

        $denyAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $principal = new class implements Principal
        {
            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }

            public function principalId(): string
            {
                return 'staff-1';
            }
        };

        try {
            $sanitizer->authorizeAndSanitize($safeSvg, $principal, $denyAll);
            self::fail('Expected missing media.upload_svg permission to be rejected.');
        } catch (MediaSecurityException $e) {
            self::assertSame('svg_permission_required', $e->reason);
            self::assertSame(403, $e->statusCode);
        }

        try {
            SvgSanitizer::assertNotRoutedToImageMagick('image/svg+xml', 'imagick');
            self::fail('Expected ImageMagick ban for SVG.');
        } catch (MediaSecurityException $e) {
            self::assertSame('svg_imagemagick_forbidden', $e->reason);
        }
    }

    public function test_pixel_bomb_rejected_pre_decode_without_gd_calls(): void
    {
        $inspector = new UploadSecurityInspector;
        $beforeDecodes = GdDriver::$decodeCount;

        // Synthetic PNG header claiming 50000 x 50000 RGBA (2500 MP).
        $ihdr = pack('NNC5', 50000, 50000, 8, 6, 0, 0, 0);
        $pngBomb = "\x89PNG\r\n\x1a\n".pack('N', strlen($ihdr)).'IHDR'.$ihdr.pack('N', 0);

        try {
            $inspector->probeRasterHeader($pngBomb);
            self::fail('Expected 50000x50000 pixel bomb to be rejected.');
        } catch (MediaSecurityException $e) {
            self::assertSame('pixel_bomb', $e->reason);
            self::assertSame(422, $e->statusCode);
        }

        // Synthetic JPEG SOF0 claiming 13000 x 1000 (> 12000 px max dimension).
        $sofPayload = pack('CnnC', 8, 1000, 13000, 3);
        $jpegWide = "\xFF\xD8\xFF\xC0".pack('n', strlen($sofPayload) + 2).$sofPayload."\xFF\xD9";
        try {
            $inspector->probeRasterHeader($jpegWide);
            self::fail('Expected 13000px wide JPEG to be rejected.');
        } catch (MediaSecurityException $e) {
            self::assertSame('pixel_bomb', $e->reason);
        }

        // Synthetic JPEG SOF0 claiming 6 channels (> 5 max channels).
        $sof6Ch = pack('CnnC', 8, 100, 100, 6);
        $jpeg6Ch = "\xFF\xD8\xFF\xC0".pack('n', strlen($sof6Ch) + 2).$sof6Ch."\xFF\xD9";
        try {
            $inspector->probeRasterHeader($jpeg6Ch);
            self::fail('Expected 6-channel JPEG to be rejected.');
        } catch (MediaSecurityException $e) {
            self::assertSame('pixel_bomb', $e->reason);
        }

        self::assertSame($beforeDecodes, GdDriver::$decodeCount, 'Pre-decode limits must never invoke GD decode.');
    }

    public function test_polyglot_rejected_by_filename_and_payload(): void
    {
        $inspector = new UploadSecurityInspector;

        try {
            $inspector->assertSafeFilename('shell.php.jpg');
            self::fail('Expected double-extension filename to be rejected.');
        } catch (MediaSecurityException $e) {
            self::assertSame('polyglot_detected', $e->reason);
        }

        try {
            $inspector->assertSafeFilename('../evil.jpg');
            self::fail('Expected traversal filename to be rejected.');
        } catch (MediaSecurityException $e) {
            self::assertSame('invalid_filename', $e->reason);
        }

        $polyglot = "\xFF\xD8\xFF\xE0<?php system(\$_GET['c']); ?>";
        try {
            $inspector->assertNotPolyglot($polyglot, 'image/jpeg');
            self::fail('Expected PHP polyglot payload to be rejected.');
        } catch (MediaSecurityException $e) {
            self::assertSame('polyglot_detected', $e->reason);
        }
    }

    public function test_fpm_ffi_disabled_and_vips_cli_only(): void
    {
        self::assertFalse(FpmFfiGuard::isFfiAllowedInSapi('fpm-fcgi', 'true'));
        self::assertFalse(FpmFfiGuard::isFfiAllowedInSapi('fpm-fcgi', '1'));
        self::assertTrue(FpmFfiGuard::isFfiAllowedInSapi('fpm-fcgi', 'false'));
        self::assertTrue(FpmFfiGuard::isFfiAllowedInSapi('fpm-fcgi', 'preload'));
        self::assertTrue(FpmFfiGuard::isFfiAllowedInSapi('cli', 'true'));

        try {
            new VipsDriver(sapiOverride: 'fpm-fcgi');
            self::fail('Expected VipsDriver to refuse fpm-fcgi SAPI.');
        } catch (MediaSecurityException $e) {
            self::assertSame('ffi_forbidden_in_fpm', $e->reason);
        }

        $nginxConf = (string) file_get_contents(dirname(__DIR__, 3).'/docs/deploy/nginx-media.conf');
        self::assertStringContainsString('php_admin_value[ffi.enable] = false', $nginxConf);
    }

    public function test_avif_sync_rejected_by_gd_and_supported_by_imgproxy(): void
    {
        $img = imagecreatetruecolor(64, 48);
        self::assertNotFalse($img);
        ob_start();
        imagejpeg($img, null, 85);
        $bytes = (string) ob_get_clean();

        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        $gd = new GdDriver;
        try {
            $gd->transform($stream, new TransformSpec(width: 32, height: 24, format: 'avif', asyncAllowed: false));
            self::fail('Expected synchronous AVIF encoding to be forbidden in GdDriver.');
        } catch (MediaSecurityException $e) {
            self::assertSame('avif_sync_forbidden', $e->reason);
        } finally {
            fclose($stream);
        }

        $imgproxy = new ImgproxyDriver(
            baseUrl: 'https://imgproxy.example.com',
            keyHex: str_repeat('aa', 32),
            saltHex: str_repeat('bb', 32),
        );
        $signed = $imgproxy->signUrl(
            'https://origin.example.com/media/source.jpg',
            new TransformSpec(width: 800, height: 600, fit: 'cover', format: 'avif', focalX: 0.35, focalY: 0.42),
        );
        self::assertStringStartsWith('https://imgproxy.example.com/', $signed);
        self::assertStringContainsString('/g:fp:0.3500:0.4200/', $signed);
        self::assertStringEndsWith('.avif', $signed);
    }

    public function test_non_round_pixel_limit_applies_to_the_selected_processor(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        $app->instance('config', new Repository(['flex-media' => ['max_image_pixels' => 999]]));
        (new MediaServiceProvider($app))->register();
        $header = pack('NNC5', 50, 20, 8, 6, 0, 0, 0);
        $this->expectException(MediaSecurityException::class);
        $app->make(ImageProcessor::class)->probe("\x89PNG\r\n\x1a\n".pack('N', strlen($header)).'IHDR'.$header.pack('N', 0));
    }

    public function test_invalid_nested_options_fail_together_before_any_upload(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        $app->instance('config', new Repository(['flex-media' => [
            'scanner' => ['enabled_on_upload' => 'invalid'],
            'processing' => ['driver' => 'imgproxy'],
            'conversion' => ['thumbnail' => ['max_widht' => 0]],
        ]]));
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessageMatches('/(?=.*scanner\.enabled_on_upload)(?=.*imgproxy\.key_hex)(?=.*thumbnail\.max_widht)/s');
        (new MediaServiceProvider($app))->register();
    }

    public function test_media_service_provider_configures_vaulter_media_content_scanner(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        $app->singleton('config', static fn (): Repository => new Repository([
            'flex-media' => [
                'scanner' => [
                    'driver' => ClamAvContentScanner::class,
                    'endpoint' => 'unix:///run/clamav/clamd.ctl',
                    'timeout_seconds' => 30,
                ],
            ],
        ]));

        $provider = new MediaServiceProvider($app);
        $provider->register();

        self::assertFalse($app->bound(ContentScanner::class));
        self::assertSame(
            ClamAvContentScanner::class,
            $app->make('config')->get('vaulter-media.scan.scanner'),
        );
        self::assertSame(
            ['config' => 'vaulter-media.scan.scanner'],
            (new VaulterMediaModule)->providedCapabilities()[ContentScanner::class],
        );

        $scanner = $app->make(ClamAvContentScanner::class);
        self::assertInstanceOf(ClamAvContentScanner::class, $scanner);
        self::assertSame('clamav', $scanner->key());
    }
}
