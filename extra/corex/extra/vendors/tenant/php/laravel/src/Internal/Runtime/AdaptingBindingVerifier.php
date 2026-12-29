<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Override;
use Packman\Attributes\Internal;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;

/** @internal Adapts ResourceDescriptor facets to physical access before delegating to a RuntimeBindingVerifier. */
#[Internal]
final readonly class AdaptingBindingVerifier implements RuntimeBindingVerifier
{
    public function __construct(
        private RuntimeBindingVerifier $inner,
        private FacetAccessFactory $accessFactory,
    ) {}

    #[Override]
    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        return $this->inner->verify(VerifierResolver::adaptVerificationInput($input, $this->accessFactory));
    }
}
