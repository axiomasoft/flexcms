<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Contracts\SaveTransportHook;
use FlexCMS\Foundation\Context\ExecutionContext;

final class NoopSaveTransportHook implements SaveTransportHook
{
    public function shouldDropAfterWrite(ExecutionContext $scope, DraftPatch $patch, DraftReceipt $receipt): bool
    {
        return false;
    }
}
