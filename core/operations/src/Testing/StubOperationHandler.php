<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Testing;

use FlexCMS\Foundation\Invocation\Contracts\OperationHandler;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class StubOperationHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        return ['ok' => true, 'input' => $input, 'parameters' => $parameters];
    }
}
