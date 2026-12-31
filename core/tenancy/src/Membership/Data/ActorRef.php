<?php

declare(strict_types=1);

namespace Flex\Tenancy\Membership\Data;

use Flex\Tenancy\Membership\Enums\ActorType;
use Flex\Tenancy\Membership\Internal\Transport\CentralValue;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ActorRef
{
    public function __construct(
        public ActorType $type,
        string $id,
    ) {
        $this->id = CentralValue::uuid(value: $id, field: 'actor.id');
    }

    public string $id;
}
