<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Contracts;

use FlexCMS\CustomFields\Schemas\Data\LockedFieldMapping;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;

#[Internal]
interface SchemaHeads
{
    public function lockForWrite(ConnectionInterface $db, DataScope $scope, EntityHandle $entity): LockedFieldMapping;

    public function effective(ConnectionInterface $db, DataScope $scope, EntityHandle $entity): LockedFieldMapping;
}
