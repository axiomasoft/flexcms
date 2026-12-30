<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Storage\Exceptions;

use FlexCMS\Foundation\Errors\Enums\CoreErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

#[Api(since: '1.0')]
final class StorageCapabilityUnavailable extends CodedException
{
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: CoreErrorCode::StorageCapabilityUnavailable, category: ErrorCategory::Unavailable, retryable: false);
    }
}
