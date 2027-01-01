<?php

declare(strict_types=1);

namespace Flex\Runtime\Data;

final readonly class TopologyOptions
{
    /**
     * @param  array<string, string>  $routes
     * @param  list<string>  $apps
     * @param  array<string, class-string>  $handlers
     * @param  array<string, array<string, string>>  $profiles
     */
    public function __construct(
        public array $routes,
        public array $apps,
        public array $handlers,
        public array $profiles,
    ) {}
}
