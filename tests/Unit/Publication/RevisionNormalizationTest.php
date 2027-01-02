<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\PublishInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChangeSet::class)]
#[CoversClass(PublishInput::class)]
final class RevisionNormalizationTest extends TestCase
{
    public function test_preparation_and_publication_have_the_same_document_and_locale_order(): void
    {
        $revisions = [
            'page-2' => ['ru' => 3, 'en' => 7],
            'empty' => [],
            'page-10' => ['ru' => 4, 'en-US' => 8, 'en' => 2],
        ];
        $expected = [
            'page-10' => ['en' => 2, 'en-US' => 8, 'ru' => 4],
            'page-2' => ['en' => 7, 'ru' => 3],
        ];
        $changes = new ChangeSet(null, $revisions);
        $input = new PublishInput('publish', null, $revisions, 'impact', 'manifest');

        self::assertSame($expected, $changes->normalizedRevisions());
        self::assertSame($expected, $input->normalizedRevisions());
        self::assertSame($expected, $changes->toCacheArray()['revisions']);
        self::assertSame($revisions, $changes->revisions);
        self::assertSame($revisions, $input->revisions);
    }

    public function test_no_explicit_revisions_when_input_or_all_locale_maps_are_empty(): void
    {
        foreach ([[], ['home' => [], 'news' => []]] as $revisions) {
            $changes = new ChangeSet(null, $revisions);
            $input = new PublishInput('publish', null, $revisions, 'impact', 'manifest');

            self::assertSame([], $changes->normalizedRevisions());
            self::assertSame([], $input->normalizedRevisions());
        }
    }

    public function test_cache_omits_legacy_base_generation_and_reads_it_as_fallback(): void
    {
        $changes = new ChangeSet(baseReleaseNo: 3, revisions: []);
        $cached = $changes->toCacheArray();

        self::assertSame(3, $cached['baseReleaseNo']);
        self::assertArrayNotHasKey('baseGeneration', $cached);
        self::assertSame(3, ChangeSet::fromCacheArray(['baseGeneration' => 3, 'revisions' => []])->baseReleaseNo);
        self::assertSame(4, ChangeSet::fromCacheArray(['baseReleaseNo' => 4, 'baseGeneration' => 3, 'revisions' => []])->baseReleaseNo);
    }
}
