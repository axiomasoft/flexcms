<?php

declare(strict_types=1);

namespace Flex\Publication\Http;

use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Queries\ReadPublishedPage;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invokable public HTML delivery controller for published CMS pages.
 */
final readonly class PublicPageController
{
    public function __construct(
        private ReadPublishedPage $reader,
        private AuthFactory $auth,
        private ?ContextStateHolder $context = null,
    ) {}

    public function __invoke(Request $request): Response
    {
        $ctx = $request->attributes->get(ExecutionContext::class);
        if (! $ctx instanceof ExecutionContext) {
            $ctx = $this->context?->current();
        }

        if (! $ctx instanceof ExecutionContext) {
            return new Response('', 404, PublicationRoutes::SECURITY_HEADERS);
        }

        $viewer = $this->auth->guard()->user();

        return $this->reader->respond(
            scope: $ctx,
            viewer: $viewer instanceof Principal ? $viewer : null,
            rawUri: $request->getRequestUri(),
            requestHost: $request->getHost(),
            ifNoneMatch: $request->headers->get('If-None-Match'),
        );
    }
}
