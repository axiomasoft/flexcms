<?php

declare(strict_types=1);

namespace Packman\Config\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Data\CompileContext;

/**
 * Contributes host or package facts into {@see CompileContext} before configuration sections compile.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface CompileContextContributor
{
    public function contribute(CompileContext $context): CompileContext;
}
