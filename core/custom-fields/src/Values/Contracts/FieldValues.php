<?php

declare(strict_types=1);

namespace Flex\CustomFields\Values\Contracts;

use Flex\CustomFields\Values\Data\FieldPatch;
use Flex\CustomFields\Values\Data\FieldValueBatch;
use Flex\CustomFields\Values\Data\FieldValueSnapshot;
use Flex\CustomFields\Values\Data\FieldWriteReceipt;
use Flex\CustomFields\Values\Data\RecordSelection;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Data\WriteToken;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldValues
{
    public function read(DataScope $scope, RecordRef $record, FieldSelection $selection): FieldValueSnapshot;

    public function readMany(DataScope $scope, RecordSelection $records, FieldSelection $selection): FieldValueBatch;

    public function update(DataScope $scope, RecordRef $record, FieldPatch $patch, WriteToken $token): FieldWriteReceipt;
}
