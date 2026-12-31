<?php

declare(strict_types=1);

namespace Flex\ImportExport\Internal\Transfer;

use Flex\ImportExport\Contracts\CancellationSignal;
use Override;
use Packman\Attributes\Internal;

#[Internal]
final class NeverCancelled implements CancellationSignal
{
    #[Override]
    public function isCancelled(): bool
    {
        return false;
    }
}
