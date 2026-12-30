<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\SnapshotNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[CoversClass(SnapshotNormalizer::class)]
final class SnapshotNormalizerTest extends TestCase
{
    private ?ExecutionContext $scope = null;

    protected function setUp(): void
    {
        $this->scope = new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    public function test_normalizes_snapshot_regardless_of_input_key_order(): void
    {
        $collection = ['cityId' => 'msk', 'limit' => 5, 'afterId' => null, 'schemaVersion' => 1];
        $city = ['id' => 'msk', 'title' => 'Moscow', 'version' => 2];
        $items = [[
            'id' => 'p-1',
            'version' => 1,
            'title' => 'Point 1',
            'address' => 'Lenina 1',
            'cityId' => 'msk',
            'cityTitle' => 'Moscow',
            'hoursText' => '09-21',
            'pickupRef' => ['provider' => 'cdek', 'code' => 'MSK1'],
            'photos' => [],
        ]];

        $digest = hash('sha256', json_encode([
            'city' => $city,
            'collection' => $collection,
            'installationId' => 'inst-1',
            'items' => $items,
            'locale' => 'ru',
            'siteId' => 'site-1',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $shuffled = [
            'items' => [[
                'photos' => [],
                'pickupRef' => ['code' => 'MSK1', 'provider' => 'cdek'],
                'hoursText' => '09-21',
                'cityTitle' => 'Moscow',
                'cityId' => 'msk',
                'address' => 'Lenina 1',
                'title' => 'Point 1',
                'version' => 1,
                'id' => 'p-1',
            ]],
            'sourceDigest' => $digest,
            'siteId' => 'site-1',
            'locale' => 'ru',
            'installationId' => 'inst-1',
            'schemaVersion' => 1,
            'city' => ['version' => 2, 'title' => 'Moscow', 'id' => 'msk'],
            'collection' => ['limit' => 5, 'cityId' => 'msk'],
        ];

        $norm = SnapshotNormalizer::verifyAndNormalize($this->scope(), $shuffled, 'points');

        self::assertSame($digest, $norm['sourceDigest']);
        self::assertSame('r1', $norm['revision']);
        self::assertSame('p-1', $norm['items'][0]['id']);
        self::assertSame(['cityId' => 'msk', 'limit' => 5, 'afterId' => null, 'schemaVersion' => 1], $norm['collectionKey']);
    }

    public function test_rejects_scope_locale_schema_unknown_key_and_tampered_digest(): void
    {
        $base = [
            'installationId' => 'inst-1',
            'siteId' => 'site-1',
            'locale' => 'ru',
            'schemaVersion' => 1,
            'collection' => ['cityId' => 'msk', 'limit' => 5],
            'city' => null,
            'items' => [],
            'sourceDigest' => str_repeat('a', 64),
        ];

        $this->assertThrowsCode('snapshot_scope_mismatch', fn (): array => SnapshotNormalizer::verifyAndNormalize($this->scope(), array_replace($base, ['siteId' => 'site-2'])));
        $this->assertThrowsCode('snapshot_locale_mismatch', fn (): array => SnapshotNormalizer::verifyAndNormalize($this->scope(), array_replace($base, ['locale' => 'en'])));
        $this->assertThrowsCode('invalid_snapshot_schema', fn (): array => SnapshotNormalizer::verifyAndNormalize($this->scope(), array_replace($base, ['schemaVersion' => 9])));
        $this->assertThrowsCode('invalid_snapshot_items', fn (): array => SnapshotNormalizer::verifyAndNormalize($this->scope(), array_replace($base, ['items' => [['id' => 'p', 'version' => 1, 'title' => 'T', 'cityId' => 'c', 'cityTitle' => 'C', 'evil' => 1]]])));
        $this->assertThrowsCode('source_changed', fn (): array => SnapshotNormalizer::verifyAndNormalize($this->scope(), $base));
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected PublicationException '{$expectedCode}'.");
        } catch (PublicationException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Fixture not initialized.');
    }
}
