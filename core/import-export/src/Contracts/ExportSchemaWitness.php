<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ExportSchemaWitness
{
    /** Verify the expected schema against the current owner projection for this scope and roster. */
    public function matches(DataScope $scope, string $expectedHash, JsonDocument $roster): bool;
}
