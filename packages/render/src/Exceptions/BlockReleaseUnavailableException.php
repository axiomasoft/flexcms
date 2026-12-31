<?php

declare(strict_types=1);

namespace Flex\Render\Exceptions;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class BlockReleaseUnavailableException extends DomainException
{
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex, nofollow',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public static function missing(): self
    {
        return new self('block_release_missing');
    }

    public static function invalidRoots(): self
    {
        return new self('block_release_invalid_roots');
    }

    public function render(Request $request): SymfonyResponse
    {
        if ($request->expectsJson() || $request->is('api/*', 'admin/content/*', 'mcp/*')) {
            return new JsonResponse([
                'type' => 'urn:flex:problem:release-unavailable',
                'status' => 503,
                'code' => 'release_unavailable',
                'title' => 'Block release is unavailable.',
            ], 503, self::SECURITY_HEADERS + ['Content-Type' => 'application/problem+json']);
        }

        return new Response(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>503 — Service Temporarily Unavailable</title></head><body><section class="fcms-error" data-status="503" data-code="release_unavailable"><h1>503 — Service Temporarily Unavailable</h1><p>The site is temporarily unavailable. Please try again shortly.</p></section></body></html>',
            503,
            self::SECURITY_HEADERS + ['Content-Type' => 'text/html; charset=UTF-8'],
        );
    }
}
