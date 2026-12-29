<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RegistrySpaceDefinitions implements SpaceDefinitions
{
    public function __construct(private Container $app) {}

    public function get(SpaceId $space): Space
    {
        return $this->registry()->get($space->value);
    }

    public function has(SpaceId $space): bool
    {
        return $this->registry()->has($space->value);
    }

    public function all(): array
    {
        return array_values($this->registry()->all());
    }

    public function default(): Space
    {
        return $this->registry()->default();
    }

    private function registry(): SpaceRegistry
    {
        return $this->app->make(SpaceRegistry::class);
    }
}
