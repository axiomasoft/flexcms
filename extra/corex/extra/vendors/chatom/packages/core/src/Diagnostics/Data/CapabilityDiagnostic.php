<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Data;

use Chatom\Diagnostics\Enums\Severity;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Stable, config-cache-safe diagnostic row for the operator doctor.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class CapabilityDiagnostic
{
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $scope,
        public string $message,
        public string $remediation,
    ) {}

    /**
     * @return array{code: string, severity: string, scope: string, message: string, remediation: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity->value,
            'scope' => $this->scope,
            'message' => $this->message,
            'remediation' => $this->remediation,
        ];
    }
}
