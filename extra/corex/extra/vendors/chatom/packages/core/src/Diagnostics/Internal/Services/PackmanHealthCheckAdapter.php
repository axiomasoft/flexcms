<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding as PackmanDoctorFinding;
use Packman\Doctor\Enums\CheckStatus;

/**
 * Adapts Packman's standard {@see PackmanHealthCheck} and {@see DoctorCheck} contracts into Chatom's space-scoped {@see HealthCheck}.
 */
#[Internal]
final readonly class PackmanHealthCheckAdapter implements HealthCheck
{
    public function __construct(
        private PackmanHealthCheck|DoctorCheck $inner,
        private bool $production = false,
    ) {}

    public function code(): string
    {
        return $this->inner instanceof PackmanHealthCheck
            ? $this->inner->code()
            : $this->inner->key();
    }

    public function runsWithoutConnection(): bool
    {
        return $this->inner instanceof PackmanHealthCheck
            ? ! $this->inner->requiresDatabase()
            : true;
    }

    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Space $space): array
    {
        $context = new DoctorContext(
            production: $this->production,
            probeStorage: true,
            sampleLimit: 25,
        );

        if ($this->inner instanceof PackmanHealthCheck) {
            [$rawFindings, $payload] = $this->inner->slice($context);

            return [
                array_map($this->mapFinding(...), $rawFindings),
                $payload,
            ];
        }

        $rawFindings = $this->inner->run($context);

        return [
            array_map($this->mapFinding(...), $rawFindings),
            [
                'title' => $this->inner->title(),
                'space' => $space->getId(),
                'findings' => count($rawFindings),
            ],
        ];
    }

    private function mapFinding(PackmanDoctorFinding $finding): DoctorFinding
    {
        $severity = match ($finding->status) {
            CheckStatus::Error => Severity::Error,
            CheckStatus::Warning => Severity::Warning,
            CheckStatus::Ok, CheckStatus::Skipped => Severity::Info,
        };

        return new DoctorFinding(
            code: $finding->code,
            severity: $severity,
            slice: $finding->slice ?? $this->code(),
            message: $finding->message,
            remediation: $finding->remediation,
        );
    }
}
