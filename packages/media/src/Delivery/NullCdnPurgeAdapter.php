<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

final class NullCdnPurgeAdapter implements CdnPurgeAdapter
{
    /** @var list<string> */
    public array $purgedUrls = [];

    /** @var list<array{siteHandle: string, shortId: string}> */
    public array $purgedAssets = [];

    /** @param list<string> $urls */
    public function purgeUrls(array $urls): void
    {
        array_push($this->purgedUrls, ...$urls);
    }

    public function purgeAsset(string $siteHandle, string $shortId): void
    {
        $this->purgedAssets[] = [
            'siteHandle' => $siteHandle,
            'shortId' => $shortId,
        ];
    }
}
