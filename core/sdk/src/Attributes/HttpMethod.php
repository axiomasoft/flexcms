<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Attributes;

/**
 * HTTP verb used by REST and Wire exposures of an operation.
 */
enum HttpMethod: string
{
    case GET = 'GET';
    case POST = 'POST';
    case PUT = 'PUT';
    case PATCH = 'PATCH';
    case DELETE = 'DELETE';

    /**
     * Whether the verb is safe (RFC 9110 §9.2.1) and therefore must never carry a mutation.
     */
    #[\NoDiscard]
    public function isSafe(): bool
    {
        return $this === self::GET;
    }
}
