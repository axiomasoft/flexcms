<?php

declare(strict_types=1);

namespace Tenant\Contracts\Verification;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Tenant HTTP/worker binding verifier operating without central catalog SQL or session advisory locks.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RuntimeBindingVerifier extends BindingVerifier {}
