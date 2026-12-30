<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Invocation\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Handler of one API operation. Kernel-owned so product modules can ship
 * handlers without depending on flexcms/operations, which dispatches them.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationHandler
{
    /**
     * Map validated input to module-owned DTOs/Actions. Context is separate from untrusted input.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>|list<mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters): array;
}
