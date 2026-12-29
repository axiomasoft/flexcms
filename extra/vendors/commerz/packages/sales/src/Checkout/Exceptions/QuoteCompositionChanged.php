<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Exceptions;

use Commerz\Errors\CommerzException;
use Commerz\Sales\Errors\Enums\SalesErrorCode;
use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;

#[Api(since: '0.1')]
final class QuoteCompositionChanged extends CommerzException
{
    public function __construct()
    {
        parent::__construct('The quote composition changed. Ask the buyer to review the new quote.');
    }

    public function code(): string
    {
        return SalesErrorCode::QuoteCompositionChanged->value;
    }

    public function context(): array
    {
        return [];
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: SalesErrorCode::QuoteCompositionChanged,
            category: ErrorCategory::Conflict,
            retryable: false,
        );
    }
}
