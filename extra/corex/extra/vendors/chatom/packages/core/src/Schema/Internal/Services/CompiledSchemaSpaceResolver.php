<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

#[Internal]
final readonly class CompiledSchemaSpaceResolver implements SchemaSpaceResolver
{
    public function __construct(private Container $container) {}

    public function resolve(?string $spaceId = null): SchemaSpace
    {
        $id = $spaceId ?? 'default';
        $registry = $this->container->make(SpaceRegistry::class);
        $owner = $registry->has($id) ? ($registry->get($id)->aliasOfId() ?? $id) : $id;

        return $this->container->make(CompiledSchema::class)->space($owner)
            ?? throw SchemaStateException::unknownSpace($owner, 'resolve');
    }
}
