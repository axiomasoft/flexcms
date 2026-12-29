<?php

declare(strict_types=1);

namespace Chatom\Authorization\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class AccessDecision
{
    public function __construct(public bool $allowed, public ?string $denialCode) {}
}
