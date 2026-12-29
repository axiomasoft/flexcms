<?php

declare(strict_types=1);

namespace Chatom\Testkit\Exceptions;

use Chatom\Testkit\Internal\Enums\TestkitErrorCode;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class UnsafeTestDatabaseException extends CodedException
{
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: TestkitErrorCode::UnsafeDatabase,
            category: ErrorCategory::Internal,
        );
    }
}
