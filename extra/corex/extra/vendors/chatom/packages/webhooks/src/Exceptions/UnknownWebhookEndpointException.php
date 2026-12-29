<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Webhooks\Enums\WebhooksErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;

#[Api(since: '1.0')]
final class UnknownWebhookEndpointException extends ChatomException
{
    public function __construct(?string $endpointId = null)
    {
        parent::__construct(
            WebhooksErrorCode::UnknownEndpoint->value,
            WebhooksErrorCode::UnknownEndpoint->category(),
            'webhook_endpoint_unknown',
            $endpointId === null ? [] : ['endpoint_id' => $endpointId],
        );
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: WebhooksErrorCode::UnknownEndpoint,
            category: WebhooksErrorCode::UnknownEndpoint->problemCategory(),
            retryable: false,
            details: $this->context(),
        );
    }
}
