<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\ProviderEffectRef;
use Flex\Foundation\Context\Data\ProviderEffectStatus;
use Flex\Foundation\Context\Data\ProviderObservation;
use Flex\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ProviderEffectLedger
{
    public function reserve(DataScope $scope, ProviderAttempt $attempt): AdmissionTicket;

    public function inspect(ProviderEffectRef $effect): ?ProviderEffectStatus;

    public function observe(AdmissionTicket $ticket, ProviderObservation $observation): void;
}
