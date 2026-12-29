<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use LogicException;
use Packman\Attributes\Internal;

/** Physical ledger belongs to the storage owner; the row keeps the original alias space. */
#[Internal]
final class DeliveryStorage
{
    public static function table(SpaceDefinitions $spaces, SpaceId $space, string $logical = 'outbox_deliveries'): string
    {
        return self::owner($spaces, $space)->table($logical);
    }

    public static function owner(SpaceDefinitions $spaces, SpaceId $space): Space
    {
        $visited = [];
        $owner = $spaces->get($space);
        $connection = $owner->connectionName();
        while (($alias = $owner->aliasOfId()) !== null) {
            if (isset($visited[$alias])) {
                throw new LogicException('DELIVERY_STORAGE_ALIAS_CYCLE');
            }
            $visited[$alias] = true;
            $owner = $spaces->get(SpaceId::from($alias));
        }

        if ($owner->connectionName() !== $connection) {
            throw new LogicException('DELIVERY_STORAGE_CONNECTION_MISMATCH');
        }

        return $owner;
    }
}
