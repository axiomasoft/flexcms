<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Laravel;

use FlexCMS\Foundation\Messaging\Internal\RedisPubSub;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Adapter availability for configuration diagnostics, without constructing a driver. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PubSubAdapters
{
    public static function redisAvailable(): bool
    {
        return class_exists(RedisPubSub::class);
    }
}
