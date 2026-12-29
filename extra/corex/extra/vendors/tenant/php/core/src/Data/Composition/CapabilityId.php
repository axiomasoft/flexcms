<?php

declare(strict_types=1);

namespace Tenant\Data\Composition;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Internal\Validation\Validate;

#[Api(since: '1.0')]
final readonly class CapabilityId
{
    public function __construct(public string $id)
    {
        if (! Validate::isQualifiedId($id)) {
            throw new InvalidArgumentException('Invalid capability');
        }
    }
}
