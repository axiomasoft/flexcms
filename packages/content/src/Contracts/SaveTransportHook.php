<?php

declare(strict_types=1);

namespace Flex\Content\Contracts;

use Flex\Content\Editing\DraftPatch;
use Flex\Content\Editing\DraftReceipt;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Seam invoked immediately after a draft write commits and before the editor accepts the response.
 * The default binding is a no-op; tests may bind a drop-simulating implementation to exercise
 * unknown(k) retry behavior without polluting the public Livewire save() signature.
 */
interface SaveTransportHook
{
    public function shouldDropAfterWrite(ExecutionContext $scope, DraftPatch $patch, DraftReceipt $receipt): bool;
}
