<?php

declare(strict_types=1);

namespace Chatom\Forum\Diagnostics;

use Chatom\Diagnostics\Data\DoctorFinding as ChatomDoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Forum\Configuration\ForumOptions;
use Chatom\Forum\Internal\ForumContextHealthCheck;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;

/** Exposes forum space isolation and configuration diagnostics to Packman DoctorChecks. */
#[Internal('Registered with Packman DoctorChecks by ForumPlugin.')]
final readonly class ForumDoctorCheck implements DoctorCheck
{
    public function __construct(
        private ForumOptions $options,
        private ?ForumContextHealthCheck $contextCheck = null,
        private ?SpaceDefinitions $spaces = null,
    ) {}

    public function key(): string
    {
        return 'chatom-forum';
    }

    public function title(): string
    {
        return 'Chatom Forum';
    }

    /** @return list<DoctorFinding> */
    public function run(DoctorContext $context): array
    {
        if ($this->options->space === 'default') {
            return [DoctorFinding::error(
                code: 'FORUM-SPACE-001',
                message: 'Forum space must be a dedicated space name, not "default".',
                remediation: 'Set chatom-forum.space to a dedicated space name such as "forum".',
                slice: 'forum.context',
            )];
        }

        if (! $context->mayProbeStorage() || ! $this->contextCheck instanceof ForumContextHealthCheck || ! $this->spaces instanceof SpaceDefinitions) {
            return [DoctorFinding::ok('FORUM-CONFIG-OK', 'Forum configuration passed static isolation checks.', slice: 'forum.context')];
        }

        $spaceId = $this->spaces->has(SpaceId::from($this->options->space))
            ? SpaceId::from($this->options->space)
            : SpaceId::from('default');
        [$rawFindings, $facts] = $this->contextCheck->slice($this->spaces->get($spaceId));
        $evidence = $this->scalarEvidence($facts);

        if ($rawFindings === []) {
            return [DoctorFinding::ok('FORUM-OK', 'Forum space context passed isolation diagnostics.', evidence: $evidence, slice: 'forum.context')];
        }

        return array_map(
            static fn (ChatomDoctorFinding $finding): DoctorFinding => match ($finding->severity) {
                Severity::Error => DoctorFinding::error($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
                Severity::Warning => DoctorFinding::warning($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
                Severity::Info => DoctorFinding::ok($finding->code, $finding->message, $finding->remediation, $evidence, $finding->slice),
            },
            $rawFindings,
        );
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
