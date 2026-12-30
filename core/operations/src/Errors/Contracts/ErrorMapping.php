<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Errors\Contracts;

use FlexCMS\Operations\Errors\Exceptions\ApiError;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Throwable;

/** Call port for the methods consumed across the owning module boundary. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ErrorMapping
{
    public function map(Throwable $error, bool $reportUnexpected = true): ApiError;
}
