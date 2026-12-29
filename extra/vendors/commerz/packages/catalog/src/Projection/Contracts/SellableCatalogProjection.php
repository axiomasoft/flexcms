<?php

declare(strict_types=1);

namespace Commerz\Catalog\Projection\Contracts;

use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Stores\Data\ChannelId;
use Packman\Attributes\Api;

/**
 * Neutral storefront catalog projection used by hosts that need to rebuild read rows.
 *
 * Rebuilding this projection only writes catalog rows. It deliberately has no access to carts,
 * so a rebuild cannot remove or rewrite cart state.
 */
#[Api(since: '0.1')]
interface SellableCatalogProjection extends StorefrontProjection
{
    /** Rebuilds all projected products for a channel and returns rows written. */
    public function rebuild(ChannelId $channel): int;

    /** Rebuilds one product, optionally limited to a channel, and returns rows written. */
    public function rebuildProduct(ProductId $product, ?ChannelId $channel = null): int;
}
