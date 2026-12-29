<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Override;
use Packman\Attributes\Internal;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;

/** @internal Adapts ResourceDescriptor facets to physical access before delegating to a RuntimeConnectionVerifier. */
#[Internal]
final readonly class AdaptingConnectionVerifier implements RuntimeConnectionVerifier
{
    public function __construct(
        private RuntimeConnectionVerifier $inner,
        private FacetAccessFactory $accessFactory,
    ) {}

    #[Override]
    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        return $this->inner->verify(VerifierResolver::adaptVerificationInput($input, $this->accessFactory));
    }

    #[Override]
    public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
    {
        return $this->inner->verifyConnection(
            VerifierResolver::adaptVerificationInput($input, $this->accessFactory),
            $connection,
        );
    }
}
