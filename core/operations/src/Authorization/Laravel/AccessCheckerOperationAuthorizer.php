<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Laravel;

use Flex\Access\Contracts\AccessChecker;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Definition\Data\Operation;
use Override;

final readonly class AccessCheckerOperationAuthorizer implements OperationAuthorizer
{
    public function __construct(
        private AccessChecker $access,
    ) {}

    #[Override]
    public function allows(Operation $operation, RequestContext $context): bool
    {
        if ($operation->ability === '') {
            return false;
        }

        $dot = strrpos($operation->ability, '.');
        if ($dot !== false) {
            return $this->access->allowed(
                $context->principal(),
                substr($operation->ability, 0, $dot),
                substr($operation->ability, $dot + 1),
            );
        }

        return $this->access->allowed($context->principal(), $operation->module, $operation->ability);
    }
}
