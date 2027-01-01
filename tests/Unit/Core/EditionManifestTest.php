<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\EditionManifest;
use App\Providers\ExtensionsProfileProvider;
use Flex\Content\ContentServiceProvider;
use Flex\Search\SearchServiceProvider;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EditionManifestTest extends TestCase
{
    public function test_capability_catalog_is_distinct_from_enabled_features(): void
    {
        foreach (Edition::cases() as $edition) {
            $manifest = EditionManifest::read(dirname(__DIR__, 3).'/editions/'.$edition->value.'/edition.json');
            self::assertSame($edition, $manifest->edition);
            self::assertSame([], $manifest->enabledCapabilities);
            $providers = Compositions::providersFor($manifest->edition, $manifest->enabledCapabilities);
            self::assertSame($edition->includesCms(), in_array(ContentServiceProvider::class, $providers, true));
            self::assertSame($edition->includesCms(), in_array(ExtensionsProfileProvider::class, $providers, true));
            self::assertNotContains(SearchServiceProvider::class, $providers);
        }
    }

    public function test_malformed_capabilities_are_rejected_before_provider_registration(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'edition-');
        self::assertIsString($path);
        try {
            file_put_contents($path, '{"edition":"cms","enabledCapabilities":[false]}');
            $this->expectException(InvalidArgumentException::class);
            EditionManifest::read($path);
        } finally {
            unlink($path);
        }
    }
}
