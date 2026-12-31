<?php

declare(strict_types=1);

namespace Flex\Media\Delivery;

use Flex\Dam\Events\AssetRevoked;

final readonly class PurgeCdnOnAssetRevoked
{
    public function __construct(
        private CdnPurgeAdapter $cdn,
    ) {}

    public function handle(AssetRevoked $event): void
    {
        if ($event->shortId === '') {
            return;
        }

        $this->cdn->purgeAsset($event->scopeId, $event->shortId);
    }
}
