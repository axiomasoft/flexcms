<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Contracts;

use FlexCMS\Foundation\Context\Data\AdmissionTicket;
use FlexCMS\Foundation\Context\Data\AttemptEvidence;
use FlexCMS\Foundation\Context\Data\OperationKey;
use FlexCMS\Foundation\Context\Enums\AdmissionKind;
use FlexCMS\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ScopeAdmission
{
    public function acquire(DataScope $scope, OperationKey $key, AdmissionKind $kind): AdmissionTicket;

    public function settle(AdmissionTicket $ticket, AttemptEvidence $evidence): void;
}
