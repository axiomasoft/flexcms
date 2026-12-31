<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\PageView;
use Flex\Render\Data\BlockPresentation;
use Symfony\Component\HttpFoundation\Response;

/** Request-local HTML controls are added after structural resolution, never to the page cache or v1. */
interface PublicBlockPresenter
{
    /**
     * Wrap HTML delivery only after the published page and its blocks have been authorized and resolved.
     *
     * @param  Closure(): Response  $next
     */
    public function respond(ExecutionContext $site, PageView $page, Closure $next): Response;

    /** @return list<BlockPresentation> */
    public function present(ExecutionContext $site, PageView $page): array;
}
