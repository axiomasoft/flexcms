<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

use DateTimeImmutable;

final readonly class ReleaseExpectation
{
    /**
     * @param  array{php: string, laravel: int, postgresql: int, os: string, architecture: string}  $platform
     * @param  list<string>  $allowedStudioIssuers
     * @param  list<string>|null  $grantedReleases
     */
    public function __construct(
        public string $product,
        public string $profile,
        public array $platform,
        public DateTimeImmutable $now,
        public bool $allowStudio = false,
        public array $allowedStudioIssuers = [],
        public ?array $grantedReleases = null,
        public ?string $baseManifestEnvelopeBytes = null,
        public bool $offlineLocalCopy = false,
        public ?string $desiredRelease = null,
    ) {}
}
