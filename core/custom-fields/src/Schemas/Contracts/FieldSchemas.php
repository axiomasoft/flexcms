<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Contracts;

use FlexCMS\CustomFields\Schemas\Data\ClaimGeneration;
use FlexCMS\CustomFields\Schemas\Data\FieldSchemaChange;
use FlexCMS\CustomFields\Schemas\Data\PlanDigest;
use FlexCMS\CustomFields\Schemas\Data\SchemaOperationRef;
use FlexCMS\CustomFields\Schemas\Data\SchemaOperationStatus;
use FlexCMS\CustomFields\Schemas\Data\SchemaPlan;
use FlexCMS\CustomFields\Schemas\Data\SchemaPlanRef;
use FlexCMS\CustomFields\Schemas\Data\SchemaRevision;
use FlexCMS\Foundation\Context\Data\OperationKey;
use FlexCMS\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldSchemas
{
    public function plan(DataScope $scope, FieldSchemaChange $change, SchemaRevision $expected): SchemaPlan;

    public function apply(DataScope $scope, SchemaPlanRef $plan, PlanDigest $expected, OperationKey $key): SchemaOperationRef;

    public function inspect(DataScope $scope, SchemaOperationRef $operation): SchemaOperationStatus;

    public function retry(DataScope $scope, SchemaOperationRef $operation, ClaimGeneration $expected): SchemaOperationStatus;

    public function cancel(DataScope $scope, SchemaOperationRef $operation, ClaimGeneration $expected): SchemaOperationStatus;
}
