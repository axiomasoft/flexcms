<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Internal;

use FlexCMS\Dam\Contracts\MediaPolicy;
use FlexCMS\Dam\Data\MediaAction;
use FlexCMS\Dam\Data\MediaContext;
use FlexCMS\Dam\Data\MediaSubject;
use Packman\Attributes\Internal;

#[Internal]
final class DenyMediaPolicy implements MediaPolicy
{
    public function allows(MediaContext $context, MediaAction $action, MediaSubject $subject): bool
    {
        return false;
    }
}
