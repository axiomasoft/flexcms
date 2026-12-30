<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Enums;

use Packman\Attributes\Api;

/**
 * `corex.pubsub.driver` — selects the PubSub implementation PubSubManager
 * delegates to (redis is the cloud default, database/null are the
 * boxed fallbacks when Redis is unavailable).
 */
#[Api(since: '1.0')]
enum PubSubDriver: string
{
    case Redis = 'redis';
    case Database = 'database';
    case Null = 'null';
}
