<?php

declare(strict_types=1);

namespace Flex\Operations\Errors\Internal;

use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Operations\Errors\Contracts\ResponseSerializer;
use Flex\Operations\Errors\Exceptions\ApiError;
use Illuminate\Http\JsonResponse;
use Override;
use Packman\Attributes\Internal;

/** @internal HTTP projection. The invoker stays transport-neutral. */
#[Internal]
final readonly class HttpResponseSerializer implements ResponseSerializer
{
    public function __construct(
        private EnvelopeSerializer $envelope,
        private ProblemDetailsSerializer $problems,
    ) {}

    #[Override]
    public function success(array $data, int $status, InvocationMetadata $metadata): JsonResponse
    {
        return $this->envelope->success(data: $data, status: $status, metadata: $metadata);
    }

    #[Override]
    public function error(ApiError $error, InvocationMetadata $metadata): JsonResponse
    {
        return $this->problems->error(error: $error, metadata: $metadata);
    }
}
