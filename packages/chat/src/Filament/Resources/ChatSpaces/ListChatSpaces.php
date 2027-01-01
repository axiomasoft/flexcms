<?php

declare(strict_types=1);

namespace Flex\Chat\Filament\Resources\ChatSpaces;

use Filament\Resources\Pages\ListRecords;
use Flex\Chat\Filament\ChatSpaceResource;

final class ListChatSpaces extends ListRecords
{
    #[\Override]
    protected static string $resource = ChatSpaceResource::class;
}
