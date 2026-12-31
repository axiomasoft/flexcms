<?php

declare(strict_types=1);

namespace Flex\Content\Contracts;

use Flex\Content\Blueprints\TypeDefinition;

/**
 * Extension port implemented by packages or Studio code to register code-first Blueprints.
 */
interface BlueprintProvider
{
    /** @return list<TypeDefinition> */
    public function blueprints(): array;
}
