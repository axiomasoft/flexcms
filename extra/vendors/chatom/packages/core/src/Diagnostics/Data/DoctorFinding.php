<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Data;

use Chatom\Diagnostics\Enums\Severity;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * One `chatom:doctor` finding: a stable code, how serious it is, the slice that found it, what is wrong and how to
 * fix it. Messages are plain sentences for an operator and never carry secrets or row ids.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DoctorFinding
{
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $slice,
        public string $message,
        public string $remediation = '',
    ) {}

    /**
     * @return array{code: string, severity: string, slice: string, message: string, remediation: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity->value,
            'slice' => $this->slice,
            'message' => $this->message,
            'remediation' => $this->remediation,
        ];
    }

    public static function fromCapability(CapabilityDiagnostic $diagnostic): self
    {
        return new self(
            code: $diagnostic->code,
            severity: $diagnostic->severity,
            slice: 'DOC-CONFIG',
            message: $diagnostic->message,
            remediation: $diagnostic->remediation,
        );
    }
}
