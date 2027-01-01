<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\Search\PublishedPageSearch;
use App\Composition\Search\PublishedSearchServiceProvider;
use Flex\Publication\Data\PublishedSearchDocument;
use Flex\Search\Data\ScopedSearchDocument;
use PHPUnit\Framework\TestCase;

final class PublishedPageSearchTest extends TestCase
{
    public function test_bridge_requires_both_publication_and_search(): void
    {
        foreach (Edition::cases() as $edition) {
            self::assertNotContains(PublishedSearchServiceProvider::class, Compositions::providersFor($edition));
            $enabled = Compositions::providersFor($edition, Capability::Search, Capability::Search);
            self::assertSame(
                $edition === Edition::PlatformCore ? 0 : 1,
                count(array_keys($enabled, PublishedSearchServiceProvider::class, true)),
            );
        }
    }

    public function test_search_uses_owner_identity_and_visibility_even_when_payload_contains_colliding_keys(): void
    {
        foreach (PublishedSearchDocument::ALLOWED_VISIBILITIES as $visibility) {
            $page = new PublishedSearchDocument('a:ru', 'site-a', 'ru', $visibility, [
                'id' => 'other',
                'locale' => 'en',
                'scope_id' => 'site-b',
                'visibility' => 'public',
                'title' => 'Главная',
                'releaseNo' => 42,
            ]);
            $document = PublishedPageSearch::document($page);
            self::assertInstanceOf(ScopedSearchDocument::class, $document);
            self::assertSame($page->toArray(), $document->toArray());
        }
    }
}
