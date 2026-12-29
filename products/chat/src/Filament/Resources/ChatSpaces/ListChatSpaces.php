<?php

declare(strict_types=1);

namespace FlexChat\Filament\Resources\ChatSpaces;

use Filament\Resources\Pages\ListRecords;
use FlexChat\Filament\ChatSpaceResource;

final class ListChatSpaces extends ListRecords
{
    protected static string $resource = ChatSpaceResource::class;
}
