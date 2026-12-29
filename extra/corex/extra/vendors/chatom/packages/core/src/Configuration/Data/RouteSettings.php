<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Http\Enums\EndpointGroup;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Compiled route-group settings shared with companion route files. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class RouteSettings
{
    /**
     * @param  list<string>  $middleware
     * @param  list<EndpointGroup>  $endpoints  optional endpoint groups the host enables (`chatom.route.endpoints`)
     * @param  list<string>  $disabledGroups  known installed typed group IDs
     */
    public function __construct(
        public string $prefix,
        public array $middleware,
        public array $endpoints = [],
        public bool $enabled = true,
        public bool $coreEnabled = true,
        public array $disabledGroups = [],
    ) {}
}
