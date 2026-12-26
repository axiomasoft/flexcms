<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Health;

use Commerz\Schema\TableNames;
use FlexCMS\Delivery\Release\Contracts\HealthProbeContributor;
use FlexStore\Storefront\Events\OrderPlacedConsumer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;

final readonly class ReceiverLagHealthProbe implements HealthProbeContributor
{
    public function __construct(private Application $app) {}

    public function probeName(): string
    {
        return 'receiver';
    }

    public function check(array &$metrics): bool
    {
        $table = $this->app->make(TableNames::class)->table('outbox_messages');
        $metrics['receiverLag'] = $this->app->make(DatabaseManager::class)->connection('pgsql')->table($table)
            ->where('type', OrderPlacedConsumer::EVENT_TYPE)
            ->whereNull('delivered_at')->count();

        return $metrics['receiverLag'] === 0;
    }
}
