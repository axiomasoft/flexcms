<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament\Resources\Pages;

use Filament\Resources\Pages\ListRecords;
use FlexCMS\Content\Filament\PageResource;

final class ListPages extends ListRecords
{
    protected static string $resource = PageResource::class;

    public string $viewMode = 'table';

    public function setViewMode(string $mode): void
    {
        if (in_array($mode, ['tree', 'table'], true)) {
            $this->viewMode = $mode;
        }
    }
}
