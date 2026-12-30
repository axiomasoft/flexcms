<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Testing;

use FlexCMS\Foundation\Invocation\Contracts\OperationHandler;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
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
