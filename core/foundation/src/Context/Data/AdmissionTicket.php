<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Data;

use Flex\Foundation\Context\Enums\AdmissionKind;
use Flex\Foundation\Data\Data\DataScope;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class AdmissionTicket
{
    public function __construct(public string $id, public DataScope $scope, public int $controlRevision, public OperationKey $key, public AdmissionKind $kind) {}
}
