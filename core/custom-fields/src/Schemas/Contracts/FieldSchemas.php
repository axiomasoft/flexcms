<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Contracts;

use Flex\CustomFields\Schemas\Data\ClaimGeneration;
use Flex\CustomFields\Schemas\Data\FieldSchemaChange;
use Flex\CustomFields\Schemas\Data\PlanDigest;
use Flex\CustomFields\Schemas\Data\SchemaOperationRef;
use Flex\CustomFields\Schemas\Data\SchemaOperationStatus;
use Flex\CustomFields\Schemas\Data\SchemaPlan;
use Flex\CustomFields\Schemas\Data\SchemaPlanRef;
use Flex\CustomFields\Schemas\Data\SchemaRevision;
use Flex\Foundation\Context\Data\OperationKey;
use Flex\Foundation\Data\Data\DataScope;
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
