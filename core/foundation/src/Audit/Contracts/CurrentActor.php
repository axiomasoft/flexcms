<?php

declare(strict_types=1);

namespace Flex\Foundation\Audit\Contracts;

use Flex\Foundation\Audit\Enums\ActorType;
use Flex\Foundation\Audit\Internal\CurrentActorResolver;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class CurrentActor
{
    public static function type(): ActorType
    {
        return CurrentActorResolver::current()->type();
    }

    public static function id(): ?string
    {
        return CurrentActorResolver::current()->id();
    }

    /** @return array<string, mixed> */
    public static function context(): array
    {
        return CurrentActorResolver::current()->context();
    }
}
