<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Foundation\Data\ReferenceCursor;
use Flex\Foundation\Foundation\Data\ReferencePage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ModuleReferences
{
    public function owner(): string;

    public function scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage;
}
