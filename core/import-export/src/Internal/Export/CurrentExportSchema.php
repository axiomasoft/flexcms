<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Internal\Export;

use Closure;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\ImportExport\Contracts\ExportSchemaWitness;
use FlexCMS\ImportExport\Exceptions\ExportUnavailable;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
final readonly class CurrentExportSchema
{
    /** @param Closure(): ?ExportSchemaWitness $witness */
    public function __construct(private Closure $witness) {}

    public function assertCurrent(DataScope $scope, string $expected, JsonDocument $roster): void
    {
        try {
            $matches = ($this->witness)()?->matches($scope, $expected, $roster);
        } catch (Throwable $exception) {
            throw new ExportUnavailable('The current export schema is unavailable.', previous: $exception);
        }

        if ($matches !== true) {
            throw new ExportUnavailable('The current export schema is unavailable or has changed.');
        }
    }
}
