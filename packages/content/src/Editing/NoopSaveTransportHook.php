<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Contracts\SaveTransportHook;
use FlexCMS\Sites\SiteScope;

final class NoopSaveTransportHook implements SaveTransportHook
{
    public function shouldDropAfterWrite(SiteScope $scope, DraftPatch $patch, DraftReceipt $receipt): bool
    {
        return false;
    }
}
