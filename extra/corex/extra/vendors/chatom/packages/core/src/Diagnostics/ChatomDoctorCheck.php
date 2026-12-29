<?php

declare(strict_types=1);

namespace Chatom\Diagnostics;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Diagnostics\Internal\Services\ConfigurationDiagnostics;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding as PackmanDoctorFinding;

/** Exposes Chatom configuration and space diagnostics to Packman's unified doctor runner. */
#[Internal('Registered with Packman DoctorChecks by ChatomServiceProvider.')]
final readonly class ChatomDoctorCheck implements DoctorCheck
{
    public function __construct(
        private RuntimeDefinitions $definitions,
        private DoctorReportBuilder $builder,
    ) {}

    public function key(): string
    {
        return 'chatom';
    }

    public function title(): string
    {
        return 'Chatom';
    }

    /** @return list<PackmanDoctorFinding> */
    public function run(DoctorContext $context): array
    {
        if (! $context->mayProbeStorage()) {
            $findings = array_map(
                static fn (DoctorFinding $finding): PackmanDoctorFinding => self::mapFinding($finding),
                array_map(DoctorFinding::fromCapability(...), ConfigurationDiagnostics::collect($this->definitions)),
            );

            return $findings === []
                ? [PackmanDoctorFinding::ok('DOC-CONFIG', 'Chatom configuration passed static readiness checks.', slice: 'DOC-CONFIG')]
                : $findings;
        }

        $report = $this->builder->build();

        if ($report->findings === []) {
            return [PackmanDoctorFinding::ok('DOC-OK', "Chatom doctor found no problems in space [{$report->space}].", evidence: ['space' => $report->space])];
        }

        return array_map(
            static fn (DoctorFinding $finding): PackmanDoctorFinding => self::mapFinding($finding, $report->space),
            $report->findings,
        );
    }

    private static function mapFinding(DoctorFinding $finding, ?string $space = null): PackmanDoctorFinding
    {
        $evidence = $space === null ? [] : ['space' => $space];

        return match ($finding->severity) {
            Severity::Error => PackmanDoctorFinding::error($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
            Severity::Warning => PackmanDoctorFinding::warning($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
            Severity::Info => PackmanDoctorFinding::ok($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
        };
    }
}
