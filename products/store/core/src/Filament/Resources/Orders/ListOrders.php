<?php

declare(strict_types=1);

namespace FlexStore\Core\Filament\Resources\Orders;

use Filament\Resources\Pages\ListRecords;
use FlexStore\Core\Filament\OrderResource;

final class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;
}
