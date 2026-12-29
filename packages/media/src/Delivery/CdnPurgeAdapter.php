<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

interface CdnPurgeAdapter
{
    /** @param list<string> $urls */
    public function purgeUrls(array $urls): void;

    public function purgeAsset(string $siteHandle, string $shortId): void;
}
