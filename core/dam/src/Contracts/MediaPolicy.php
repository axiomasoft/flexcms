<?php

declare(strict_types=1);

namespace Flex\Dam\Contracts;

use Flex\Dam\Data\MediaAction;
use Flex\Dam\Data\MediaContext;
use Flex\Dam\Data\MediaSubject;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MediaPolicy
{
    public function allows(MediaContext $context, MediaAction $action, MediaSubject $subject): bool;
}
