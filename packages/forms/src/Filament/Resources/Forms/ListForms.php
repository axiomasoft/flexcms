<?php

declare(strict_types=1);

namespace Flex\Forms\Filament\Resources\Forms;

use Filament\Resources\Pages\ListRecords;
use Flex\Forms\Filament\FormResource;

final class ListForms extends ListRecords
{
    #[\Override]
    protected static string $resource = FormResource::class;
}
