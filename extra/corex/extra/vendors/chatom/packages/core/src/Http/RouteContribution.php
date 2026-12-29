<?php

declare(strict_types=1);

namespace Chatom\Http;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** A trusted, declarative file in the owner's package, inside the host Chatom API policy. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class RouteContribution
{
    /** @param list<string> $middleware
     * @param  list<string>  $requiresEndpointGroups
     */
    public function __construct(
        public string $id,
        public string $file,
        public string $uriPrefix = '',
        public string $namePrefix = '',
        public array $middleware = [],
        public array $requiresEndpointGroups = [],
    ) {}
}
