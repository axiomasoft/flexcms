<?php

declare(strict_types=1);

namespace Flex\Forms\Http;

use Flex\Forms\Data\FormEntry;
use Flex\Forms\Exceptions\FormException;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Data\OperationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Invokable HTTP API controller for `POST /api/v1/forms/{handle}/submit`.
 * Zero Closures so `route:cache` remains clean.
 */
final readonly class SubmitFormController
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private SubmitFormOperation $operation,
    ) {}

    public function __invoke(Request $request, string $handle): JsonResponse
    {
        $ctx = $request->attributes->get(ExecutionContext::class);

        if (! $ctx instanceof ExecutionContext) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:forbidden',
                'title' => 'Forbidden',
                'status' => 403,
                'code' => 'forbidden',
            ], 403, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        $opCtx = $request->attributes->get(OperationContext::class);
        if (! $opCtx instanceof OperationContext) {
            $opCtx = OperationContext::guest($ctx);
        }

        $idempotencyKey = $request->header('Idempotency-Key');
        $senderSource = $request->ip() ?? 'unknown';
        $senderHash = hash('sha256', $ctx->installationId.':'.$ctx->scope->scopeId.':'.$senderSource);
        /** @var array<string, mixed> $payload */
        $payload = $request->all();

        try {
            $result = $this->operation->handle(
                scope: $ctx,
                opCtx: $opCtx,
                entry: new FormEntry(
                    handle: $handle,
                    payload: $payload,
                    idempotencyKey: is_string($idempotencyKey) ? $idempotencyKey : null,
                    senderHash: $senderHash,
                ),
            );

            return new JsonResponse(
                $result->toArray(),
                $result->httpStatus,
                self::SECURITY_HEADERS + $result->headers,
            );
        } catch (FormException $e) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:'.str_replace('_', '-', $e->errorCode),
                'title' => $e->errorCode,
                'status' => $e->httpStatus,
                'code' => $e->errorCode,
                'detail' => $e->getMessage(),
            ], $e->httpStatus, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }
    }
}
