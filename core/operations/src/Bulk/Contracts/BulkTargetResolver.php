<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bulk\Contracts;

use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface BulkTargetResolver
{
    public function operationId(RequestContext $context, JsonDocument $input): string;
}
