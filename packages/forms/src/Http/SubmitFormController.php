<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Http;

use FlexCMS\Forms\Exceptions\FormException;
use FlexCMS\Forms\Operations\SubmitFormOperation;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Operations\Invocation\Data\OperationContext;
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
        $opCtx = $request->attributes->get(OperationContext::class);

        if (! $ctx instanceof ExecutionContext || ! $opCtx instanceof OperationContext) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:forbidden',
                'title' => 'Forbidden',
                'status' => 403,
                'code' => 'forbidden',
            ], 403, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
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
                handle: $handle,
                payload: $payload,
                idempotencyKey: is_string($idempotencyKey) ? $idempotencyKey : null,
                senderHash: $senderHash,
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
