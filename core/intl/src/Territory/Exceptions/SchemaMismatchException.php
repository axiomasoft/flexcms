<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Territory\Exceptions;

use FlexCMS\Intl\Errors\Enums\IntlErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

#[Api(since: '1.0')]
final class SchemaMismatchException extends CodedException
{
    public function __construct(string $detail = 'Localized field or schema hash mismatch.')
    {
        parent::__construct($detail);
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: IntlErrorCode::SchemaMismatchException, category: ErrorCategory::Conflict, retryable: false);
    }
}
