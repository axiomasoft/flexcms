<?php

declare(strict_types=1);

namespace Tenant\Contracts\Verification;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Privileged provisioning/recovery binding verifier operating against the direct central catalog.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ManagementBindingVerifier extends BindingVerifier {}
