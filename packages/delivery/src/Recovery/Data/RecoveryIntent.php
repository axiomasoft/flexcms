<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\Data\TrustRoots;

final readonly class RecoveryIntent
{
    /**
     * @param  array{php: string, laravel: int, postgresql: int, os: string, architecture: string}  $platform
     * @param  array<string, string>  $expectedObjects  relativePath/objectRef => expected sha256
     */
    public function __construct(
        public string $operationId,
        public string $installationId,
        public string $accountId,
        public string $product,
        public string $profile,
        public string $backupId,
        public string $releaseId,
        public string $manifestPath,
        public ?string $baseManifestPath,
        public string $releaseTreeDir,
        public string $expectedSchemaPlanDigest,
        public int $expectedEntitlementSequence,
        public string $startLsn,
        public string $secondOrderCommitLsn,
        public string $targetLsn,
        public string $archivedThroughLsn,
        public int $expectedTimeline,
        public string $objectStoreRoot,
        public array $expectedObjects,
        public TrustRoots $trustRoots,
        public array $platform,
        public DateTimeImmutable $now,
        public string $reservationFile,
        public bool $isolated = true,
        public bool $externalTrafficDisabled = true,
        public bool $autoSendPaused = true,
    ) {}
}
