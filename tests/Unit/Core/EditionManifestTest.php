<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Composition\Capability;
use App\Composition\Composition;
use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\EditionManifest;
use App\Providers\ExtensionsProfileProvider;
use Flex\Content\ContentServiceProvider;
use Flex\Search\SearchServiceProvider;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditionManifestTest extends TestCase
{
    public function test_capability_catalog_is_distinct_from_enabled_features(): void
    {
        foreach (Edition::cases() as $edition) {
            $manifest = EditionManifest::read(dirname(__DIR__, 3).'/editions/'.$edition->value.'/edition.json');
            self::assertSame($edition, $manifest->edition);
            $metadata = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/editions/'.$edition->value.'/edition.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($metadata);
            self::assertSame(array_column(Capability::forEdition($edition), 'value'), $metadata['optionalCapabilities']);
            self::assertSame([], $manifest->enabledCapabilities);
            $providers = Compositions::providersFor($manifest->edition, ...$manifest->enabledCapabilities);
            self::assertSame($edition->includesCms(), in_array(ContentServiceProvider::class, $providers, true));
            self::assertSame($edition->includesCms(), in_array(ExtensionsProfileProvider::class, $providers, true));
            self::assertNotContains(SearchServiceProvider::class, $providers);
        }
    }

    public function test_missing_provider_cannot_silently_disable_an_enabled_capability(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('missing provider');
        /** @var class-string<ServiceProvider> $missing */
        $missing = 'Tests\\MissingOptionalServiceProvider';
        (new Composition('optional', [], [$missing]))->activeProviders();
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCapabilities(): iterable
    {
        yield 'non-string value' => ['[false]'];
        yield 'not installed in platform' => ['["chat"]'];
        yield 'misspelling' => ['["tenacy"]'];
        yield 'duplicate' => ['["search","search"]'];
        yield 'null' => ['null'];
    }

    #[DataProvider('invalidCapabilities')]
    public function test_malformed_capabilities_are_rejected_before_provider_registration(string $capabilities): void
    {
        $path = tempnam(sys_get_temp_dir(), 'edition-');
        self::assertIsString($path);
        try {
            file_put_contents($path, '{"edition":"platform-core","enabledCapabilities":'.$capabilities.'}');
            $this->expectException(InvalidArgumentException::class);
            EditionManifest::read($path);
        } finally {
            unlink($path);
        }
    }
}
