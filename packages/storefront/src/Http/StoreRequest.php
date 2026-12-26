<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Http;

use Closure;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\StoreBinding;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StoreRequest
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $site = app(ResolveSite::class)->handle(SiteInput::http($request));
        app(StoreBinding::class)->resolve($site);
        $response = app(PublicExecution::class)->run($site, Viewer::guest(), PublicAction::Read, fn (): Response => $next($request));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
