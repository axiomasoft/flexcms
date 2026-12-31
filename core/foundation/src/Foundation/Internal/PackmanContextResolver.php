<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Internal;

use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextResolverInterface;

/** Adapts CoreX's account context without capturing request-local state. */
#[Internal]
final readonly class PackmanContextResolver implements ContextResolverInterface
{
    public function __construct(private TenantContextResolver $resolver) {}

    public function current(): ?TenantContext
    {
        try {
            return $this->resolver->current();
        } catch (CentralContextException) {
            return null;
        }
    }
}
