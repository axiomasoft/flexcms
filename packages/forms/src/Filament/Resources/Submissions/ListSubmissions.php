<?php

declare(strict_types=1);

namespace Flex\Forms\Filament\Resources\Submissions;

use Filament\Resources\Pages\ListRecords;
use Flex\Forms\Filament\SubmissionResource;

final class ListSubmissions extends ListRecords
{
    #[\Override]
    protected static string $resource = SubmissionResource::class;
}
