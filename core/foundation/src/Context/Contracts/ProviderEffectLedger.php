<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Contracts;

use FlexCMS\Foundation\Context\Data\AdmissionTicket;
use FlexCMS\Foundation\Context\Data\ProviderAttempt;
use FlexCMS\Foundation\Context\Data\ProviderEffectRef;
use FlexCMS\Foundation\Context\Data\ProviderEffectStatus;
use FlexCMS\Foundation\Context\Data\ProviderObservation;
use FlexCMS\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ProviderEffectLedger
{
    public function reserve(DataScope $scope, ProviderAttempt $attempt): AdmissionTicket;

    public function inspect(ProviderEffectRef $effect): ?ProviderEffectStatus;

    public function observe(AdmissionTicket $ticket, ProviderObservation $observation): void;
}
