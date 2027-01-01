<?php

declare(strict_types=1);

namespace Flex\Forms\Http;

use Flex\Forms\Exceptions\FormException;
use Flex\Forms\PresentForm;
use Flex\Forms\ReceiveSubmission;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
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
        if (! $ctx instanceof ExecutionContext) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:hidden',
                'title' => 'Not Found',
                'status' => 404,
                'code' => 'hidden',
            ], 404, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        try {
            $result = $this->receiver->handle(
                site: $ctx,
                token: $token,
                bytes: (int) $request->headers->get('Content-Length', '0'),
                readBody: static function (int $limit) use ($request): string {
                    // Defer reading until the permit and rate limit have been checked.
                    $raw = $request->getContent();
                    if ($raw === '' && $request->post() !== []) {
                        $raw = http_build_query($request->post());
                    }

                    return substr($raw, 0, $limit);
                },
            );

            $back = $request->headers->get('Referer');
            if (! $request->expectsJson() && is_string($back) && str_starts_with($back, '/')
                && ! str_starts_with($back, '//') && ! str_contains($back, '\\')) {
                return new RedirectResponse($back, 303, self::SECURITY_HEADERS);
            }

            return new JsonResponse(['receipt' => $result->submissionId], $result->httpStatus, self::SECURITY_HEADERS + $result->headers);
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
