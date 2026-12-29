<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Routing;

use Packman\Attributes\Internal;

#[Internal]
final readonly class CompiledRouteContribution
{
    /** @param list<string> $middleware
     * @param  list<string>  $requiresEndpointGroups
     */
    public function __construct(
        public string $owner,
        public string $id,
        public string $file,
        public string $uriPrefix = '',
        public string $namePrefix = '',
        public array $middleware = [],
        public array $requiresEndpointGroups = [],
        public bool $enabled = true,
        public string $fileHash = '',
    ) {}
}
