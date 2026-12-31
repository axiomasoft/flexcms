<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Filament\Resources\ChatSpaces;

use Filament\Resources\Pages\ListRecords;
use FlexCMS\Chat\Filament\ChatSpaceResource;

final class ListChatSpaces extends ListRecords
{
    protected static string $resource = ChatSpaceResource::class;
}
