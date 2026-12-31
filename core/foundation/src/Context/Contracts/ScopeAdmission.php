<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\AttemptEvidence;
use Flex\Foundation\Context\Data\OperationKey;
use Flex\Foundation\Context\Enums\AdmissionKind;
use Flex\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ScopeAdmission
{
    public function acquire(DataScope $scope, OperationKey $key, AdmissionKind $kind): AdmissionTicket;

    public function settle(AdmissionTicket $ticket, AttemptEvidence $evidence): void;
}
