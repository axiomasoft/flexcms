<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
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
