<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Contracts;

use Flex\CustomFields\Schemas\Data\LockedFieldMapping;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;

#[Internal]
interface SchemaHeads
{
    public function lockForWrite(ConnectionInterface $db, DataScope $scope, EntityHandle $entity): LockedFieldMapping;

    public function effective(ConnectionInterface $db, DataScope $scope, EntityHandle $entity): LockedFieldMapping;
}
