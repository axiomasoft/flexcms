<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Http;

use FlexCMS\Forms\Exceptions\FormException;
use FlexCMS\Forms\PresentForm;
use FlexCMS\Forms\ReceiveSubmission;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invokable browser form submission endpoint for `POST /forms/contact/{token}`
 * matching the permit URL emitted by {@see PresentForm}.
 */
final readonly class ContactFormController
{
    public const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private ReceiveSubmission $receiver,
    ) {}

    public function __invoke(Request $request, string $token): Response
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext && function_exists('app') && app()->bound(ExecutionContext::class)) {
            $ctx = app(ExecutionContext::class);
        }

        if (! $ctx instanceof ExecutionContext) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:hidden',
                'title' => 'Not Found',
                'status' => 404,
                'code' => 'hidden',
            ], 404, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        $rawContent = $request->getContent();
        if ($rawContent === '' && $request->post() !== []) {
            $rawContent = http_build_query($request->post());
        }
        $length = strlen($rawContent);

        try {
            $result = $this->receiver->handle(
                site: $ctx,
                token: $token,
                bytes: $length,
                readBody: static fn (int $limit): string => substr($rawContent, 0, $limit),
            );

            if ($request->expectsJson()) {
                return new JsonResponse($result, 201, self::SECURITY_HEADERS);
            }

            $back = $request->headers->get('Referer');
            if (is_string($back) && $back !== '' && str_starts_with($back, '/')) {
                return redirect($back, 303)->withHeaders(self::SECURITY_HEADERS);
            }

            return new JsonResponse($result, 201, self::SECURITY_HEADERS);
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
