<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Contracts;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Access for module-owned adapters invoked by an Action within the current operation. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RequestContextProvider
{
    public function current(): RequestContext;
}
