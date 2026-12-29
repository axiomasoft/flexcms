<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament\Resources\Submissions;

use Filament\Resources\Pages\ListRecords;
use FlexCMS\Forms\Filament\SubmissionResource;

final class ListSubmissions extends ListRecords
{
    protected static string $resource = SubmissionResource::class;
}
