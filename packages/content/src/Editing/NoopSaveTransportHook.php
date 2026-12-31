<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Contracts\SaveTransportHook;
use Flex\Foundation\Context\ExecutionContext;

final class NoopSaveTransportHook implements SaveTransportHook
{
    public function shouldDropAfterWrite(ExecutionContext $scope, DraftPatch $patch, DraftReceipt $receipt): bool
    {
        return false;
    }
}
