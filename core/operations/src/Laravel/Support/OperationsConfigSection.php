<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel\Support;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReportSectionInterface;

#[Internal]
final class OperationsConfigSection implements ConfigReportSectionInterface
{
    public function __construct(private readonly ApiOptions $options) {}

    public function order(): int
    {
        return 20;
    }

    public function options(): array
    {
        return [ApiOptions::class => ['flex-operations']];
    }

    public function secretKeys(): array
    {
        return [];
    }

    public function secretDefaults(): array
    {
        return [];
    }

    public function drivers(): array
    {
        return ! $this->options->requirePhysicalTenancy
            ? ['NOTICE [opt-out] flex-operations.require_physical_tenancy=false']
            : [];
    }

    public function adapters(): array
    {
        return [];
    }
}
