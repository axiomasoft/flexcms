<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use FlexCMS\Runtime\Http\ContextRequestBoundaryMiddleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tenant\Exceptions\TenantFailure;

final class RecoveryGenerationFence extends TenantFailure implements HttpExceptionInterface
{
    public const string CODE = 'FENCED_RECOVERY_GENERATION';

    private function __construct(
        private readonly string $problemTypePrefix = 'urn:app:error:',
    ) {
        parent::__construct('unavailable');
        $this->message = self::CODE;
    }

    public static function assertMatches(mixed $expected, mixed $observed): void
    {
        if (! is_string($expected) || preg_match('/\A[0-9a-f]{32}\z/', $expected) !== 1
            || ! is_string($observed) || ! hash_equals($expected, $observed)) {
            self::reject();
        }
    }

    public static function reject(string $problemTypePrefix = 'urn:app:error:'): never
    {
        throw new self($problemTypePrefix);
    }

    public function render(?Request $request = null): JsonResponse
    {
        return ContextRequestBoundaryMiddleware::problem(
            $request,
            $this->problemTypePrefix,
            'fenced_recovery_generation',
            'Fenced recovery generation',
            503,
            'Tenant database recovery generation is fenced.',
            retryable: true,
        );
    }

    public function getStatusCode(): int
    {
        return 503;
    }

    /** @return array<string, string|list<string>> */
    public function getHeaders(): array
    {
        return [];
    }
}
