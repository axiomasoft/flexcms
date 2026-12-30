<?php

declare(strict_types=1);

namespace FlexStore\Core\Http;

use Closure;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ExecutionContextRunner;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Contracts\StoreContextResolver;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Purpose;

final readonly class StoreRequest
{
    public function __construct(
        private StoreContextResolver $resolver,
        private StoreBinding $binding,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        [$context, $principal] = $this->resolver->resolve($request);
        $this->binding->resolve($context);

        app()->instance(ExecutionContext::class, $context);
        app()->instance(Principal::class, $principal);

        if (app()->bound(ExecutionContextRunner::class)) {
            $response = app(ExecutionContextRunner::class)->run($context, new Purpose('store:read'), static fn (): Response => $next($request));
        } else {
            $response = $next($request);
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
