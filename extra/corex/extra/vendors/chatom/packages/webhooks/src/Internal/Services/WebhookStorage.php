<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Spaces\Space;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Packman\Attributes\Internal;

/** Resolve webhook models against the space that owns their ledger. */
#[Internal]
final class WebhookStorage
{
    public static function delivery(Space $space): WebhookDelivery
    {
        /** @var class-string<WebhookDelivery> $class */
        $class = $space->model('webhook_delivery');
        $model = new $class;
        $model->setConnection($space->connectionName());
        $model->setTable($space->table('webhook_deliveries'));

        return $model->followSpaceKeys($space->idStrategyKey());
    }

    public static function endpoint(Space $space): WebhookEndpoint
    {
        /** @var class-string<WebhookEndpoint> $class */
        $class = $space->model('webhook_endpoint');
        $model = new $class;
        $model->setConnection($space->connectionName());
        $model->setTable($space->table('webhook_endpoints'));

        return $model->followSpaceKeys($space->idStrategyKey());
    }
}
