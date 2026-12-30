<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Values\Contracts;

use FlexCMS\CustomFields\Values\Data\FieldPatch;
use FlexCMS\CustomFields\Values\Data\FieldValueBatch;
use FlexCMS\CustomFields\Values\Data\FieldValueSnapshot;
use FlexCMS\CustomFields\Values\Data\FieldWriteReceipt;
use FlexCMS\CustomFields\Values\Data\RecordSelection;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\FieldSelection;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Foundation\Data\Data\WriteToken;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldValues
{
    public function read(DataScope $scope, RecordRef $record, FieldSelection $selection): FieldValueSnapshot;

    public function readMany(DataScope $scope, RecordSelection $records, FieldSelection $selection): FieldValueBatch;

    public function update(DataScope $scope, RecordRef $record, FieldPatch $patch, WriteToken $token): FieldWriteReceipt;
}
