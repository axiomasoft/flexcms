<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Contracts;

use FlexCMS\Dam\Data\MediaAction;
use FlexCMS\Dam\Data\MediaContext;
use FlexCMS\Dam\Data\MediaSubject;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MediaPolicy
{
    public function allows(MediaContext $context, MediaAction $action, MediaSubject $subject): bool;
}
