<?php

declare(strict_types=1);

namespace Tests\Unit\Installer;

use DateTimeImmutable;
use FlexCMS\Delivery\Bootstrap\ArtifactVerifier;
use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\Data\DownloadResult;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedArchive;
use FlexCMS\Delivery\Trust\Data\VerifiedDelivery;
use FlexCMS\Delivery\Trust\Data\VerifiedManifest;
use FlexCMS\Delivery\Trust\TrustException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZipArchive;

#[CoversClass(ArtifactVerifier::class)]
final class ArtifactVerifierTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/flexcms_artifact_test_'.bin2hex(random_bytes(6));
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

    public function test_verifies_valid_zip_archive_against_manifest_and_delivery(): void
    {
        $path = $this->createZip('release.zip', ['manifest.json' => '{}', 'src/app.php' => '<?php']);
        $size = (int) filesize($path);
        $hash = (string) hash_file('sha256', $path);

        $manifest = $this->manifest($size, $hash);
        $download = new DownloadResult($path, $size, $hash, 'dl-ref-1');
        $delivery = $this->delivery($hash, '2027-01-01T00:00:00Z');

        $verified = (new ArtifactVerifier)->verify(
            $manifest,
            $download,
            $delivery,
            new DateTimeImmutable('2026-12-26T00:00:00Z'),
        );

        self::assertSame($path, $verified->archivePath);
        self::assertSame($size, $verified->size);
        self::assertSame($hash, $verified->sha256);
        self::assertSame('b1', $verified->releaseId);
        self::assertSame(2, $verified->entryCount);
    }

    public function test_rejects_missing_file_and_symlink(): void
    {
        $missing = $this->tmpDir.'/missing.zip';
        $manifest = $this->manifest(10, str_repeat('a', 64));

        $this->assertThrowsCode(
            'archive_missing',
            static fn (): VerifiedArchive => (new ArtifactVerifier)->verify($manifest, new DownloadResult($missing, 10, str_repeat('a', 64), 'r')),
        );

        $real = $this->createZip('real.zip', ['a.txt' => 'ok']);
        $link = $this->tmpDir.'/link.zip';
        symlink($real, $link);

        $this->assertThrowsCode(
            'archive_missing',
            fn (): VerifiedArchive => (new ArtifactVerifier)->verify(
                $this->manifest((int) filesize($real), (string) hash_file('sha256', $real)),
                new DownloadResult($link, (int) filesize($real), (string) hash_file('sha256', $real), 'r'),
            ),
        );
    }

    public function test_rejects_size_mismatch_digest_mismatch_delivery_mismatch_and_expired_delivery(): void
    {
        $path = $this->createZip('release.zip', ['a.txt' => 'hello']);
        $size = (int) filesize($path);
        $hash = (string) hash_file('sha256', $path);
        $download = new DownloadResult($path, $size, $hash, 'dl-1');

        $this->assertThrowsCode(
            'archive_size_mismatch',
            fn (): VerifiedArchive => (new ArtifactVerifier)->verify($this->manifest($size + 1, $hash), $download),
        );

        $this->assertThrowsCode(
            'archive_digest_mismatch',
            fn (): VerifiedArchive => (new ArtifactVerifier)->verify($this->manifest($size, str_repeat('f', 64)), $download),
        );

        $this->assertThrowsCode(
            'delivery_digest_mismatch',
            fn (): VerifiedArchive => (new ArtifactVerifier)->verify(
                $this->manifest($size, $hash),
                $download,
                $this->delivery(str_repeat('0', 64), '2027-01-01T00:00:00Z'),
                new DateTimeImmutable('2026-12-26T00:00:00Z'),
            ),
        );

        try {
            (new ArtifactVerifier)->verify(
                $this->manifest($size, $hash),
                $download,
                $this->delivery($hash, '2026-12-01T00:00:00Z'),
                new DateTimeImmutable('2026-12-26T00:00:00Z'),
            );
            self::fail('Expected TrustException for expired delivery.');
        } catch (TrustException $e) {
            self::assertSame('renew_delivery', $e->errorCode);
        }
    }

    public function test_rejects_corrupt_zip_even_when_size_and_digest_match(): void
    {
        $path = $this->tmpDir.'/corrupt.zip';
        file_put_contents($path, 'definitely-not-a-valid-zip-archive');
        $size = (int) filesize($path);
        $hash = (string) hash_file('sha256', $path);

        $this->assertThrowsCode(
            'archive_corrupt',
            fn (): VerifiedArchive => (new ArtifactVerifier)->verify(
                $this->manifest($size, $hash),
                new DownloadResult($path, $size, $hash, 'dl-1'),
            ),
        );
    }

    /** @param array<string, string> $files */
    private function createZip(string $name, array $files): string
    {
        $path = $this->tmpDir.'/'.$name;
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        $zip->close();

        return $path;
    }

    private function manifest(int $size, string $digest): VerifiedManifest
    {
        $h = str_repeat('1', 64);

        return new VerifiedManifest(
            format: 'release.v1',
            issuer: 'flexcms-publisher',
            kid: 'pub-1',
            product: 'flexcms',
            profile: 'cms',
            releaseId: 'b1',
            baseReleaseId: null,
            baseManifestDigest: null,
            sequence: 1,
            sourceCommit: str_repeat('a', 40),
            packageSetDigest: $h,
            composerLockDigest: $h,
            pnpmLockDigest: $h,
            assetsDigest: $h,
            registryDigest: $h,
            schemaPlanDigest: $h,
            platform: ['php' => '8.5', 'laravel' => 12, 'postgresql' => 17, 'os' => 'linux', 'architecture' => 'x86_64'],
            readRange: [1, 1],
            writeRange: [1, 1],
            artifactDigest: $digest,
            size: $size,
            expandedSize: max(1, $size * 2),
            expiresAt: new DateTimeImmutable('2027-01-01T00:00:00Z'),
            envelopeDigest: $h,
            isStudio: false,
        );
    }

    private function delivery(string $digest, string $validUntil): VerifiedDelivery
    {
        return new VerifiedDelivery(
            format: 'delivery.v1',
            issuer: 'flexcms-issuer',
            kid: 'del-1',
            grantId: 'g-1',
            installationId: 'inst-1',
            releaseId: 'b1',
            packageId: null,
            digest: $digest,
            validUntil: new DateTimeImmutable($validUntil),
            deliveryRef: 'dl-ref-1',
            envelopeDigest: str_repeat('b', 64),
        );
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected BootstrapException with errorCode '{$expectedCode}'.");
        } catch (BootstrapException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }
}
