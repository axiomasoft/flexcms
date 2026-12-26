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
            return $channel;
        }

        return is_array($scope->channel) ? $scope->channel : null;
    }
}
