<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Contracts;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ClientRequestContext extends RequestContext
{
    public function clientId(): string;
}
