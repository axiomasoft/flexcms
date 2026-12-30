<?php

declare(strict_types=1);

namespace Vaulter\Media\Contracts\Attachments;

use DateTimeInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Media\Data\Snapshots\MediaUrlContext;

/**
 * Extension seam for resolving public, temporary/signed, or CDN/imgproxy URLs for CAS media blobs.
 * Implementations MUST never return direct object-store URLs for encrypted or non-intact blobs.
 */
#[Spi(SpiKind::Implement, since: '1.0')]
interface MediaUrlResolver
{
    public function url(MediaUrlContext $context): ?string;

    public function temporaryUrl(MediaUrlContext $context, DateTimeInterface $expiresAt): ?string;
}
