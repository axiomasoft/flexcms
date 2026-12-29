<?php

declare(strict_types=1);

namespace Packman\Doctor\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorReport;

/**
 * Executes diagnostic checks and builds an immutable {@see DoctorReport}.
 */
#[Spi(kind: SpiKind::Call, since: '1.1')]
interface DoctorRunner
{
    /**
     * @param  list<string>  $prefixes  empty selects every registered check
     * @param  bool  $exposeMessages  keep redacted exception message details when a check throws
     */
    public function run(DoctorContext $context, array $prefixes = [], bool $exposeMessages = false): DoctorReport;
}
