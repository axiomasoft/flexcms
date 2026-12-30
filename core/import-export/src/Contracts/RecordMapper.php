<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use FlexCMS\ImportExport\Data\MappingResult;
use FlexCMS\ImportExport\Data\MappingSnapshot;
use FlexCMS\ImportExport\Data\SourceRow;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RecordMapper
{
    public function map(SourceRow $row, MappingSnapshot $mapping): MappingResult;
}
