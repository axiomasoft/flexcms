<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

/**
 * Typed request input for ResolvePage::handle(SiteScope, Viewer, PageRequest): PageView.
 */
final readonly class PageRequest
{
    public function __construct(
        public string $rawUri,
        public string $requestHost = '',
        public string $representation = 'page_v1',
    ) {}
}
