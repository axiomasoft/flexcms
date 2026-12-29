<?php

declare(strict_types=1);

namespace Chatom\Poll\Diagnostics;

use Chatom\Diagnostics\Enums\Severity;
use Chatom\Poll\Diagnostics\Internal\StoredSourcesHealthCheck;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;

/** Exposes poll stored-source health diagnostics to Packman DoctorChecks. */
#[Internal('Registered with Packman DoctorChecks by PollPlugin.')]
final readonly class PollDoctorCheck implements DoctorCheck
{
    public function __construct(
        private StoredSourcesHealthCheck $storedSources,
        private SpaceDefinitions $spaces,
    ) {}

    public function key(): string
    {
        return 'chatom-poll';
    }

    public function title(): string
    {
        return 'Chatom Poll';
    }

    /** @return list<DoctorFinding> */
    public function run(DoctorContext $context): array
    {
        if (! $context->mayProbeStorage()) {
            return [DoctorFinding::ok('POLL-SCHEMA-OK', 'Poll schema definitions passed static checks.', slice: 'chatom.poll')];
        }

        $findings = [];
        $okEvidence = [];

        foreach ($this->spaces->all() as $space) {
            [$rawFindings, $facts] = $this->storedSources->slice($space);
            $evidence = $this->scalarEvidence($facts);
            $evidence['space'] = $space->getId();
            $okEvidence = $evidence;

            foreach ($rawFindings as $finding) {
                $findings[] = match ($finding->severity) {
                    Severity::Error => DoctorFinding::error($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
                    Severity::Warning => DoctorFinding::warning($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
                    Severity::Info => DoctorFinding::ok($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
                };
            }
        }

        if ($findings === []) {
            return [DoctorFinding::ok('POLL-OK', 'Poll stored sources passed diagnostics.', evidence: $okEvidence, slice: 'chatom.poll.stored-sources')];
        }

        return $findings;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, bool|float|int|string|null>
     */
    private function scalarEvidence(array $facts): array
    {
        $evidence = [];

        foreach ($facts as $key => $value) {
            if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
                $evidence[$key] = $value;
            }
        }

        return $evidence;
    }
}
