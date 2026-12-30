<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Membership\Exceptions;

use FlexCMS\Tenancy\Errors\Enums\TenancyErrorCode;
use LogicException;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\DescribesError;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;

#[Api(since: '1.0')]
final class PairStoreViolation extends LogicException implements DescribesError
{
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: TenancyErrorCode::PairStoreViolation, category: ErrorCategory::Internal, retryable: false);
    }
}
