<?php

declare(strict_types=1);

namespace App\Bridge\Boot;

require_once dirname(__DIR__).'/packages/storefront/src/autoload.php';

final class StorefrontServiceProvider extends \FlexStore\Storefront\StorefrontServiceProvider
{
    public function register(): void
    {
        parent::register();
        $this->app->bind('store.receiver.lag', static function ($app): int {
            $table = $app->make(\Commerz\Schema\TableNames::class)->table('outbox_messages');

            return $app['db']->connection('pgsql')->table($table)
                ->where('type', \FlexStore\Storefront\Events\OrderPlacedConsumer::EVENT_TYPE)
                ->whereNull('delivered_at')->count();
        });
    }
}
