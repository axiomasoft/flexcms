<?php

declare(strict_types=1);

namespace Chatom\Spaces;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Exceptions\ScopeUnavailableException;

/** Projects the host's current scope for each read, including worker rehydration. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PackmanTenantContext implements TenantContext
{
    public function __construct(private ContextResolverInterface $context) {}

    public function current(): ?TenantKey
    {
        $id = $this->context->current()?->id();
        if ($id === null || $id === '') {
            throw new ScopeUnavailableException;
        }

        return in_array($id, ['global', 'system'], true) ? null : TenantKey::from($id);
    }
}
