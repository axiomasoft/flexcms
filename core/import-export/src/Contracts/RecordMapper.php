<?php

declare(strict_types=1);

namespace Flex\ImportExport\Contracts;

use Flex\ImportExport\Data\MappingResult;
use Flex\ImportExport\Data\MappingSnapshot;
use Flex\ImportExport\Data\SourceRow;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RecordMapper
{
    public function map(SourceRow $row, MappingSnapshot $mapping): MappingResult;
}
