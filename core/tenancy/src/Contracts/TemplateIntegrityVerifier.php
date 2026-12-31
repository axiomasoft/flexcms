<?php

declare(strict_types=1);

namespace Flex\Tenancy\Contracts;

use Flex\Tenancy\Provisioning\Data\ClaimRequest;
use Flex\Tenancy\Provisioning\Data\QualifiedTemplate;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TemplateIntegrityVerifier
{
    public function qualify(ClaimRequest $request): QualifiedTemplate;
}
