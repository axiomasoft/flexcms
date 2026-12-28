<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Capabilities;

use FlexCMS\Sites\Contracts\SiteChannelValidator;
use FlexCMS\Sites\Denied;

final class StoreChannelValidator implements SiteChannelValidator
{
    public function validate(object $site, array $topology): array
    {
        if (! property_exists($site, 'site_id') || ! property_exists($site, 'account_id')) {
            throw new Denied('channel');
        }
        $siteId = $site->site_id;
        $accountId = $site->account_id;
        if (! is_string($siteId) || ! is_string($accountId)) {
            throw new Denied('channel');
        }
        $channels = $topology['channels'] ?? null;
        $channel = is_array($channels) ? ($channels[$siteId] ?? null) : null;
        if (! is_array($channel) || array_keys($channel) !== ['storeId', 'sellerId', 'channel']
            || $channel['storeId'] !== $siteId || $channel['sellerId'] !== $accountId
            || ! array_all($channel, fn ($v): bool => is_string($v) && trim($v) !== '')) {
            throw new Denied('channel');
        }

        return $channel;
    }
}
