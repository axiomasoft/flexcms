<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Http;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Queries\ReadPublishedPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invokable public HTML delivery controller for published CMS pages.
 * Zero closures so `php artisan route:cache` always passes.
 */
final readonly class PublicPageController
{
    public function __construct(
        private ReadPublishedPage $reader,
    ) {}

    public function __invoke(Request $request): Response
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext && function_exists('app') && app()->bound(ExecutionContext::class)) {
            $ctx = app(ExecutionContext::class);
        }

        if (! $ctx instanceof ExecutionContext) {
            return response('', 404, PublicationRoutes::SECURITY_HEADERS);
        }

        $viewer = Auth::guard()->user();

        return $this->reader->respond(
            scope: $ctx,
            viewer: is_object($viewer) ? $viewer : null,
            rawUri: $request->getRequestUri(),
            requestHost: $request->getHost(),
            respond: static function (array $rendered) use ($request): Response {
                $status = is_int($rendered['status'] ?? null) ? $rendered['status'] : 404;
                /** @var array<string, string> $headers */
                $headers = [];
                if (is_array($rendered['headers'] ?? null)) {
                    foreach ($rendered['headers'] as $name => $value) {
                        if (is_string($name) && is_string($value)) {
                            $headers[$name] = $value;
                        }
                    }
                }

                $etag = $headers['ETag'] ?? null;
                $ifNoneMatch = $request->headers->get('If-None-Match');
                if (
                    $status === 200
                    && is_string($etag)
                    && $etag !== ''
                    && is_string($ifNoneMatch)
                    && trim($ifNoneMatch) === $etag
                ) {
                    return response('', 304, $headers);
                }

                $html = is_string($rendered['html'] ?? null) ? $rendered['html'] : '';
                if (! isset($headers['Content-Type']) && $status !== 301 && $status !== 302 && $status !== 307 && $status !== 308) {
                    $headers['Content-Type'] = 'text/html; charset=UTF-8';
                }

                return response($html, $status, $headers);
            },
        );
    }
}
