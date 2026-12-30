<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Membership\Data;

use FlexCMS\Tenancy\Membership\Enums\ActorType;
use FlexCMS\Tenancy\Membership\Internal\Transport\CentralValue;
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
