<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Internal;

use FlexCMS\Sites\Contracts\PublicFormSubmissionGate;

final readonly class ActiveFormSubmissionGate implements PublicFormSubmissionGate
{
    public function allowsSubmissions(): bool
    {
        return true;
    }
}
