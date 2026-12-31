<?php

declare(strict_types=1);

namespace Flex\Publication\Filament\Resources\Redirects;

use Filament\Resources\Pages\ListRecords;
use Flex\Publication\Filament\RedirectResource;

final class ListRedirects extends ListRecords
{
    protected static string $resource = RedirectResource::class;
}
