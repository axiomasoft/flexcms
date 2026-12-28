<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use Closure;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Sites\SiteScope;
use Symfony\Component\HttpFoundation\Response;

/** Request-local HTML controls are added after structural resolution, never to the page cache or v1. */
interface PublicBlockPresenter
{
    /**
     * Wrap HTML delivery only after the published page and its blocks have been authorized and resolved.
     *
     * @param  Closure(): Response  $next
     */
    public function respond(SiteScope $site, PageView $page, Closure $next): Response;

    /** @return list<BlockPresentation> */
    public function present(SiteScope $site, PageView $page): array;
}
