<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Capabilities;

use FlexCMS\Sites\Contracts\SiteChannelValidator;
use FlexCMS\Sites\Denied;

final class StoreChannelValidator implements SiteChannelValidator
{
    public function validate(object $site, array $topology): ?array
    {
        $channel = $topology['channels'][$site->site_id] ?? null;
        if (! is_array($channel) || array_keys($channel) !== ['storeId', 'sellerId', 'channel']
            || $channel['storeId'] !== $site->site_id || $channel['sellerId'] !== $site->account_id
            || ! array_all($channel, fn ($v) => is_string($v) && trim($v) !== '')) {
            throw new Denied('channel');
        }

        return $channel;
    }
}
