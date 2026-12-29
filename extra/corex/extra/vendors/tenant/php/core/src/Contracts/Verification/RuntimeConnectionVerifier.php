<?php

declare(strict_types=1);

namespace Tenant\Contracts\Verification;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;

/**
 * Runtime binding verifier that verifies the exact admitted driver connection directly.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RuntimeConnectionVerifier extends RuntimeBindingVerifier
{
    public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding;
}
