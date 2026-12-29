<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use CoreX\Context\ExecutionContext;
use FlexCMS\Content\Contracts\SaveTransportHook;

final class NoopSaveTransportHook implements SaveTransportHook
{
    public function shouldDropAfterWrite(ExecutionContext $scope, DraftPatch $patch, DraftReceipt $receipt): bool
    {
        return false;
    }
}
