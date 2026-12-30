<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Data;

use FlexCMS\Foundation\Context\Data\TenantContext;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MediaContext
{
    public function __construct(public TenantContext $tenant, public string $actorKind, public ?string $actorId)
    {
        if ($actorKind === '' || ($actorKind === 'user' && ($actorId === null || $actorId === ''))) {
            throw new InvalidArgumentException('Invalid trusted media actor.');
        }
    }
}
