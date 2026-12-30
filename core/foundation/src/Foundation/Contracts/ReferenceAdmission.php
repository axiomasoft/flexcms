<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Foundation\Contracts;

use FlexCMS\Foundation\Context\Data\AdmissionTicket;
use FlexCMS\Foundation\Context\Data\ProviderAttempt;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface ReferenceAdmission
{
    public function enlist(DataScope $scope, ConnectionInterface $connection, ModuleRef $target, ModuleRef ...$also): void;

    public function reserve(DataScope $scope, ProviderAttempt $attempt, ModuleRef $target, ModuleRef ...$also): AdmissionTicket;
}
