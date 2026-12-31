<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Contracts;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Trusted invocation context handed to an OperationHandler, separate from untrusted input. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RequestContext
{
    public function tenant(): TenantContext;

    public function principal(): Principal;

    public function metadata(): InvocationMetadata;
}
