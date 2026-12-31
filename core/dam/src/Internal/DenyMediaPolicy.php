<?php

declare(strict_types=1);

namespace Flex\Dam\Internal;

use Flex\Dam\Contracts\MediaPolicy;
use Flex\Dam\Data\MediaAction;
use Flex\Dam\Data\MediaContext;
use Flex\Dam\Data\MediaSubject;
use Packman\Attributes\Internal;

#[Internal]
final class DenyMediaPolicy implements MediaPolicy
{
    public function allows(MediaContext $context, MediaAction $action, MediaSubject $subject): bool
    {
        return false;
    }
}
