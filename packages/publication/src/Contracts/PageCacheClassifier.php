<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Flex\Publication\Data\PageView;
use Flex\Publication\Enums\CacheEnvelope;

/**
 * Extension point allowing modules and third-party packages to override or tighten
 * the HTTP CacheEnvelope classification of a rendered public page.
 *
 * Returning null defers classification to the next classifier or built-in defaults.
 */
interface PageCacheClassifier
{
    public function classify(PageView $view, string $fragmentsHtml): ?CacheEnvelope;
}
