<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Support;

use FlexCMS\Sites\SiteScope;

final class StoreChannel
{
    /** @return ?array<string, mixed> */
    public static function fromScope(SiteScope $scope): ?array
    {
        $channel = $scope->attribute('commerce.channel');
        if (is_array($channel)) {
            /** @var array<string, mixed> $channel */
            return $channel;
        }

        /** @var array<string, mixed>|null $scopeChannel */
        $scopeChannel = is_array($scope->channel) ? $scope->channel : null;

        return $scopeChannel;
    }
}
