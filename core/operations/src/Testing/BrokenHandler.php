<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class BrokenHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        throw new RuntimeException('SQLSTATE secret_password private_table');
    }
}
