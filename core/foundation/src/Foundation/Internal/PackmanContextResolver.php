<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Foundation\Internal;

use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Context\Exceptions\CentralContextException;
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
