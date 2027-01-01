<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Bundle\Config\ArchiveLimitsConfigSection;
use Flex\Bundle\Data\ArchiveLimits;
use Flex\Content\Config\PreviewConfigSection;
use Flex\Content\Data\PreviewOptions;
use Flex\Media\Config\MediaConfigSection;
use Flex\Media\Data\MediaOptions;
use Flex\Publication\Config\PublicationCacheConfigSection;
use Flex\Publication\Data\PublicationCacheOptions;
use Packman\Config\ConfigCompiler;
use Packman\Config\Data\CompileContext;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\TestCase;

final class CmsConfigurationTest extends TestCase
{
    public function test_package_sections_preserve_cache_selection_and_archive_limits(): void
    {
        $settings = (new ConfigCompiler)->compile(
            [new ArchiveLimitsConfigSection, new MediaConfigSection, new PreviewConfigSection, new PublicationCacheConfigSection],
            [
                'flexcms' => ['bundle' => ['max_blob_bytes' => 4096]],
                'publication' => ['page_cache_store' => 'pages', 'page_cache_ttl' => 900],
            ],
            new CompileContext('testing', '', [], null, allowUnsafe: false),
        );

        self::assertSame(4096, $settings->get(ArchiveLimits::class)->maxBlobBytes);
        self::assertNull($settings->get(MediaOptions::class)->signingKey);
        $preview = $settings->get(PreviewOptions::class);
        self::assertSame('file', $preview->store('database'));
        self::assertSame('file', $preview->store('array'));
        self::assertSame('redis', $preview->store('redis'));
        self::assertSame('previews', (new PreviewOptions('previews'))->store('array'));
        self::assertSame('pages', $settings->get(PublicationCacheOptions::class)->pageStore);
        self::assertSame(900, $settings->get(PublicationCacheOptions::class)->pageTtlSeconds);
    }

    public function test_mistyped_limit_and_short_media_key_are_rejected_together(): void
    {
        try {
            (new ConfigCompiler)->compile(
                [new ArchiveLimitsConfigSection, new MediaConfigSection],
                ['flexcms' => [
                    'bundle' => ['max_blob_bytes' => -5, 'max_section_byte' => 1],
                    'media' => ['signing_key' => 'too-short'],
                ]],
                new CompileContext('testing', '', [], null, allowUnsafe: false),
            );
            self::fail('Expected invalid configuration.');
        } catch (InvalidConfiguration $error) {
            self::assertStringContainsString('flexcms.bundle.max_blob_bytes', $error->getMessage());
            self::assertStringContainsString('flexcms.bundle.max_section_byte', $error->getMessage());
            self::assertStringContainsString('flexcms.media.signing_key', $error->getMessage());
            self::assertStringNotContainsString('too-short', $error->getMessage());
        }
    }
}
