<?php

declare(strict_types=1);

namespace Flex\Extensions\Filament\Resources\Extensions;

use Filament\Resources\Pages\ListRecords;
use Flex\Extensions\Filament\ExtensionResource;

final class ListExtensions extends ListRecords
{
    protected static string $resource = ExtensionResource::class;
}
