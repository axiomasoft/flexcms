<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Delivery\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ChannelDescriptor
{
    public function __construct(public string $key, public string $version, public bool $supportsIdempotency, public bool $supportsReconciliation, public ?int $dedupWindowSeconds, public string $dedupScope) {}
}
