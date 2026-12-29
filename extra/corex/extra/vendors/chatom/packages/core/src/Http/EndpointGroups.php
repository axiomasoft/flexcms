<?php

declare(strict_types=1);

namespace Chatom\Http;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Stable HTTP adapter identity, independent of endpoint URLs. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class EndpointGroups
{
    public const string CORE_API = 'chatom.core.api';
}
