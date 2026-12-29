<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use DateTimeImmutable;
use FlexCMS\Trust\Verify\Data\TrustKey;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexCMS\Trust\Verify\Data\VerifiedDelivery;
use FlexCMS\Trust\Verify\Data\VerifiedManifest;
use FlexCMS\Trust\Verify\EnvelopeVerifier;
use FlexCMS\Trust\Verify\ReleaseVerifier;
use FlexCMS\Trust\Verify\TrustException;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ReleaseArchiveVerificationTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/flexcms_rel_archive_'.bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $entries = @scandir($this->tmpDir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->tmpDir.'/'.$entry);
                }
            }
        }
        @rmdir($this->tmpDir);
    }

    public function test_release_verifier_verifies_archive_and_rejects_mismatch(): void
    {
        $path = $this->tmpDir.'/release.zip';
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('manifest.json', '{}');
        $zip->close();

        $size = (int) filesize($path);
        $hash = (string) hash_file('sha256', $path);
        $manifest = new VerifiedManifest(
            format: 'release.v1',
            issuer: 'flexcms',
            kid: 'k1',
            product: 'flexcms',
            profile: 'cms',
            releaseId: 'b1',
            baseReleaseId: null,
            baseManifestDigest: null,
            sequence: 1,
            sourceCommit: str_repeat('a', 40),
            packageSetDigest: str_repeat('a', 64),
            composerLockDigest: str_repeat('a', 64),
            pnpmLockDigest: str_repeat('a', 64),
            assetsDigest: str_repeat('a', 64),
            registryDigest: str_repeat('a', 64),
            schemaPlanDigest: str_repeat('a', 64),
            platform: ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => 'x86_64'],
            readRange: [1, 1],
            writeRange: [1, 1],
            artifactDigest: $hash,
            size: $size,
            expandedSize: 2,
            expiresAt: new DateTimeImmutable('2027-01-01T00:00:00Z'),
            envelopeDigest: str_repeat('b', 64),
            isStudio: false,
            baseManifest: null,
        );
        $delivery = new VerifiedDelivery(
            format: 'delivery.v1',
            issuer: 'catalog',
            kid: 'd1',
            grantId: 'g1',
            installationId: 'inst-1',
            releaseId: 'b1',
            packageId: null,
            digest: $hash,
            validUntil: new DateTimeImmutable('2027-01-01T00:00:00Z'),
            deliveryRef: 'ref-1',
            envelopeDigest: str_repeat('c', 64),
        );

        $kp = sodium_crypto_sign_keypair();
        $pub = base64_encode(sodium_crypto_sign_publickey($kp));
        $verifier = new ReleaseVerifier(new EnvelopeVerifier(new TrustRoots(
            version: 1,
            rootKid: 'k1',
            rootPublicKeyB64: $pub,
            trustSetDigest: str_repeat('a', 64),
            keys: [new TrustKey('k1', 'flexcms', 'release.v1', $pub, 'release')],
        )));

        $archive = $verifier->verifyArchive($manifest, $path, $delivery, new DateTimeImmutable('2026-12-26T00:00:00Z'));
        self::assertSame($hash, $archive->sha256);
        self::assertSame(1, $archive->entryCount);

        $this->expectException(TrustException::class);
        $verifier->verifyArchive($manifest, $path, $delivery, new DateTimeImmutable('2027-01-02T00:00:00Z'));
    }
}
