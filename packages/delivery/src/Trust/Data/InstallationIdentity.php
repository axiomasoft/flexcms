<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class InstallationIdentity
{
    public function __construct(
        public string $installationId,
        public string $product,
        public string $profile,
        public string $domain,
        public ?string $expectedIssuer = null,
    ) {}
}
