<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

use DateTimeImmutable;

final readonly class VerifiedReceipt
{
    /**
     * @param  list<string>  $grantedReleases
     * @param  list<array{grantId: string, packageId: string, versions: list<string>, site: string, reenable: bool}>  $addons
     */
    public function __construct(
        public string $format,
        public string $issuer,
        public string $kid,
        public int $sequence,
        public string $receiptId,
        public string $installationId,
        public string $licenseRef,
        public string $product,
        public string $profile,
        public string $domain,
        public DateTimeImmutable $issuedAt,
        public string $runGrant,
        public DateTimeImmutable $updatesUntil,
        public array $grantedReleases,
        public array $addons,
        public string $mode,
        public string $envelopeDigest,
        public string $rawEnvelopeBytes,
    ) {}
}
