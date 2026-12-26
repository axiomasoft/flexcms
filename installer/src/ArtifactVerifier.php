<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use DateTimeImmutable;
use FlexCMS\Delivery\Bootstrap\Data\DownloadResult;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedArchive;
use FlexCMS\Delivery\Trust\Data\VerifiedDelivery;
use FlexCMS\Delivery\Trust\Data\VerifiedManifest;
use FlexCMS\Delivery\Trust\DeliveryVerifier;
use ZipArchive;

final readonly class ArtifactVerifier
{
    public function verify(
        VerifiedManifest $manifest,
        DownloadResult $download,
        ?VerifiedDelivery $delivery = null,
        ?DateTimeImmutable $now = null,
    ): VerifiedArchive {
        if ($delivery instanceof VerifiedDelivery && $now instanceof DateTimeImmutable) {
            (new DeliveryVerifier)->assertNotExpired($delivery, $now);
        }
        $path = $download->archivePath;
        if (! is_file($path) || is_link($path)) {
            throw new BootstrapException(
                'verify_archive',
                'archive_missing',
                'Downloaded archive file does not exist.',
                'retry_download_without_reactivation',
            );
        }

        clearstatcache(true, $path);
        $actualSize = filesize($path);
        if ($actualSize === false || $actualSize !== $manifest->size) {
            throw new BootstrapException(
                'verify_archive',
                'archive_size_mismatch',
                "Archive size mismatch: expected {$manifest->size} bytes, got ".($actualSize === false ? 'unknown' : (string) $actualSize).'.',
                'cleanup_staging_and_retry_download',
                ['expectedSize' => $manifest->size, 'actualSize' => $actualSize === false ? -1 : $actualSize],
            );
        }

        $actualHash = hash_file('sha256', $path);
        if (! is_string($actualHash) || ! hash_equals($manifest->artifactDigest, $actualHash)) {
            throw new BootstrapException(
                'verify_archive',
                'archive_digest_mismatch',
                'Archive SHA-256 digest does not match signed release manifest.',
                'cleanup_staging_and_retry_download',
            );
        }

        if ($delivery instanceof VerifiedDelivery && ! hash_equals($delivery->digest, $actualHash)) {
            throw new BootstrapException(
                'verify_archive',
                'delivery_digest_mismatch',
                'Archive SHA-256 digest does not match signed delivery grant.',
                'cleanup_staging_and_retry_download',
            );
        }

        $zip = new ZipArchive;
        $openCode = $zip->open($path, ZipArchive::CHECKCONS);
        if ($openCode !== true) {
            throw new BootstrapException(
                'verify_archive',
                'archive_corrupt',
                "Archive failed ZIP structural integrity check (code {$openCode}).",
                'cleanup_staging_and_retry_download',
            );
        }

        $entryCount = $zip->numFiles;
        $zip->close();

        if ($entryCount < 1) {
            throw new BootstrapException(
                'verify_archive',
                'archive_empty',
                'Release archive contains no entries.',
                'cleanup_staging_and_retry_download',
            );
        }

        return new VerifiedArchive(
            archivePath: $path,
            size: $actualSize,
            sha256: $actualHash,
            releaseId: $manifest->releaseId,
            entryCount: $entryCount,
        );
    }
}
