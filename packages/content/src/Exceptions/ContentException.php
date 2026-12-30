<?php

declare(strict_types=1);

namespace FlexCMS\Content\Exceptions;

use DomainException;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ContentException extends DomainException
{
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Content-Type' => 'application/problem+json',
    ];

    /**
     * @param  list<array{field?: string, code: string, message?: string}>  $errors
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message = '',
        public readonly array $errors = [],
        public readonly array $meta = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, $httpStatus, $previous);
    }

    public function problemType(): string
    {
        return 'urn:flex:problem:'.str_replace('_', '-', $this->errorCode);
    }

    /**
     * @return array<string, mixed>
     */
    public function toProblem(string $requestId): array
    {
        $problem = [
            'type' => $this->problemType(),
            'status' => $this->httpStatus,
            'code' => $this->errorCode,
            'title' => $this->getMessage(),
            'requestId' => $requestId,
        ];
        if ($this->errors !== []) {
            $problem['errors'] = $this->errors;
        }

        return $problem;
    }

    /**
     * Suppresses default error-level reporting (testing.ERROR) for expected 4xx domain/auth/conflict denials.
     */
    public function report(): bool
    {
        return $this->httpStatus < 500;
    }

    /**
     * Renders ContentException on HTTP/Livewire requests as RFC-7807 problem+json with the exact
     * domain HTTP status, no-store headers, and `content.denied` notice log (never leaking foreign values).
     */
    public function render(Request $request): Response
    {
        $requestId = (string) Str::uuid();
        $siteId = null;
        if (array_key_exists('site', $this->meta)) {
            $siteId = is_string($this->meta['site']) ? $this->meta['site'] : null;
        } elseif ($request->attributes->has('content.resolved_site')) {
            $attrSite = $request->attributes->get('content.resolved_site');
            $siteId = is_string($attrSite) ? $attrSite : null;
        } elseif (function_exists('app') && app()->bound(ExecutionContext::class)) {
            $siteId = app(ExecutionContext::class)->scope->scopeId;
        }

        $operation = is_string($this->meta['operation'] ?? null)
            ? $this->meta['operation']
            : ($request->headers->has('X-Livewire') ? 'livewire.update' : 'content.http');

        if (function_exists('logger')) {
            logger()->notice('content.denied', [
                'operation' => $operation,
                'site' => $siteId,
                'status' => $this->httpStatus,
                'code' => $this->errorCode,
                'reason' => $this->errorCode,
                'requestId' => $requestId,
            ]);
        }

        return response()->json(
            $this->toProblem($requestId),
            $this->httpStatus,
            self::SECURITY_HEADERS,
        );
    }
}
