<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Diagnostics;

use Chatom\Diagnostics\Data\DoctorFinding as ChatomDoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Webhooks\Configuration\WebhooksOptions;
use Chatom\Webhooks\Internal\Plugin\WebhookBacklogDoctorSlice;
use Chatom\Webhooks\Internal\Plugin\WebhookWorkerDoctorSlice;
use Chatom\Webhooks\Internal\Services\EgressProfileDoctorSlice;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;

/** Exposes webhooks configuration, egress profiles, and backlog diagnostics to Packman DoctorChecks. */
#[Internal('Registered with Packman DoctorChecks by WebhooksPlugin.')]
final readonly class WebhooksDoctorCheck implements DoctorCheck
{
    public function __construct(
        private WebhooksOptions $options,
        private WebhookWorkerDoctorSlice $workerSlice,
        private EgressProfileDoctorSlice $egressSlice,
        private WebhookBacklogDoctorSlice $backlogSlice,
        private SpaceDefinitions $spaces,
    ) {}

    public function key(): string
    {
        return 'chatom-webhooks';
    }

    public function title(): string
    {
        return 'Chatom Webhooks';
    }

    /** @return list<DoctorFinding> */
    public function run(DoctorContext $context): array
    {
        $findings = [];

        if (! $context->mayProbeStorage()) {
            if ($this->options->leaseSeconds <= $this->options->timeout) {
                $findings[] = DoctorFinding::error(
                    code: 'DOC-WORKER-001',
                    message: 'Webhook lease_seconds does not outlive timeout.',
                    remediation: 'Set chatom-webhooks.lease_seconds greater than chatom-webhooks.timeout.',
                    slice: 'DOC-WORKER',
                );
            }

            return $findings === []
                ? [DoctorFinding::ok('WEBHOOKS-CONFIG-OK', 'Webhooks configuration passed static readiness checks.', slice: 'chatom.webhooks')]
                : $findings;
        }

        $spaces = $this->spaces->all();
        $first = true;
        foreach ($spaces as $space) {
            $slices = $first
                ? [$this->workerSlice, $this->egressSlice, $this->backlogSlice]
                : [$this->backlogSlice];
            $first = false;
            foreach ($slices as $slice) {
                [$rawFindings, $facts] = $slice->slice($space);
                $evidence = $this->scalarEvidence($facts);
                foreach ($rawFindings as $finding) {
                    $findings[] = $this->mapFinding($finding, $evidence);
                }
            }
        }

        return $findings === []
            ? [DoctorFinding::ok('WEBHOOKS-OK', 'Webhooks delivery policy, egress profiles, and backlog checks passed.', slice: 'chatom.webhooks')]
            : $findings;
    }

    /** @param array<string, bool|float|int|string|null> $evidence */
    private function mapFinding(ChatomDoctorFinding $finding, array $evidence): DoctorFinding
    {
        return match ($finding->severity) {
            Severity::Error => DoctorFinding::error($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
            Severity::Warning => DoctorFinding::warning($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
            Severity::Info => DoctorFinding::ok($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
        };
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
