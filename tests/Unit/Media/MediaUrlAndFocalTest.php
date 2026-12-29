<?php

declare(strict_types=1);

namespace Tests\Unit\Media;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Media\Delivery\HostSignedUrlSigner;
use FlexCMS\Media\Delivery\MediaUrlBuilder;
use FlexCMS\Media\View\ImageComponent;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Vaulter\Media\Content\ImmutableContentIdentity;

final class MediaUrlAndFocalTest extends TestCase
{
    public function test_public_url_matches_contract_and_forbids_raw_sha256(): void
    {
        $vector = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3).'/plan/platform-architecture/target/golden-vectors/media-asset-and-tombstone.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($vector);
        /** @var array{asset: array{shortId: string, slug: string, sha256: string, version: int, focalX: float, focalY: float}} $vector */
        $asset = $vector['asset'];

        $builder = new MediaUrlBuilder;
        $specHash = $builder->specHash(1600, null, 'cover', 82, 'webp', $asset['focalX'], $asset['focalY']);
        $url = $builder->publicUrl('s1', $asset['shortId'], $asset['version'], $specHash, $asset['slug'], 1600, 'webp');

        self::assertSame(
            sprintf('/media/p/s1/%s/v1-%s/warehouse-entrance-1600w.webp', $asset['shortId'], $specHash),
            $url,
        );
        self::assertStringNotContainsString($asset['sha256'], $url);
        self::assertSame(0, preg_match('/[0-9a-f]{64}/i', $url));

        // Changing focal point MUST change spec_hash and URL.
        $altSpecHash = $builder->specHash(1600, null, 'cover', 82, 'webp', 0.80, 0.20);
        self::assertNotSame($specHash, $altSpecHash);
        self::assertNotSame(
            $url,
            $builder->publicUrl('s1', $asset['shortId'], $asset['version'], $altSpecHash, $asset['slug'], 1600, 'webp'),
        );

        // Raw SHA-256 inside URL MUST be rejected.
        $this->expectException(InvalidArgumentException::class);
        $builder->publicUrl('s1', $asset['shortId'], 1, $specHash, $asset['sha256'], 1600, 'webp');
    }

    public function test_host_signed_url_signer_round_trips_and_rejects_expired_or_tampered_url(): void
    {
        $signer = new HostSignedUrlSigner('https://media.example.com', 'super-secret-signing-key-32bytes!');
        $identity = new ImmutableContentIdentity(
            blobId: 'blob-1',
            scopeKey: 'tenant:acc-1',
            disk: 'local',
            storageKey: 't-acc-1/ab/cd/'.str_repeat('1', 64),
            storageVersion: 'v1',
            sha256: str_repeat('1', 64),
            size: 1234,
        );

        $now = new DateTimeImmutable('2026-12-29T12:00:00Z', new DateTimeZone('UTC'));
        $expires = $now->modify('+5 minutes');
        $signed = $signer->sign($identity, $expires);

        self::assertTrue($signer->verify($signed->url, $identity, $now));
        self::assertFalse($signer->verify($signed->url, $identity, $now->modify('+10 minutes')));
        self::assertFalse($signer->verify($signed->url.'0', $identity, $now));
    }

    public function test_image_component_emits_focal_object_position_and_safe_loading(): void
    {
        $component = new ImageComponent(
            src: '/media/p/s1/a7K9mP2xQ4nR/v1-9f3c2a1b4d8e7f01/warehouse-1600w.webp',
            alt: 'Warehouse entrance',
            width: 1600,
            height: 1200,
            loading: 'eager',
            focalX: 0.35,
            focalY: 0.42,
        );

        self::assertSame('object-position: 35.00% 42.00%;', $component->objectPosition());
        self::assertSame('eager', $component->safeLoading());

        $fallback = new ImageComponent(src: '/media/p/s1/a7K9mP2xQ4nR/v1-9f3c2a1b4d8e7f01/x-800w.webp', loading: 'invalid');
        self::assertSame('lazy', $fallback->safeLoading());
    }
}
