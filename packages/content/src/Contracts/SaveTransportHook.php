<?php

declare(strict_types=1);

namespace FlexCMS\Content\Contracts;

use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Seam invoked immediately after a draft write commits and before the editor accepts the response.
 * The default binding is a no-op; tests may bind a drop-simulating implementation to exercise
 * unknown(k) retry behavior without polluting the public Livewire save() signature.
 */
interface SaveTransportHook
{
    public function shouldDropAfterWrite(ExecutionContext $scope, DraftPatch $patch, DraftReceipt $receipt): bool;
}
