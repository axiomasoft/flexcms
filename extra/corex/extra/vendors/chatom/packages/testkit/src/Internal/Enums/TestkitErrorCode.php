<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Enums;

use Chatom\Errors\Enums\ErrorCategory;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ErrorCode;

#[Internal]
enum TestkitErrorCode: string implements ErrorCode
{
    case UnsafeDatabase = 'testkit.unsafe_database';

    public function value(): string
    {
        return $this->value;
    }

    public function category(): ErrorCategory
    {
        return ErrorCategory::Internal;
    }
}
