<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament\Resources\Redirects;

use Filament\Resources\Pages\ListRecords;
use FlexCMS\Publication\Filament\RedirectResource;

final class ListRedirects extends ListRecords
{
    protected static string $resource = RedirectResource::class;
}
