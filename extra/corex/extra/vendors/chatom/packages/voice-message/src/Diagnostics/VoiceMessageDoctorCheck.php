<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Diagnostics;

use Chatom\Diagnostics\Data\DoctorFinding as ChatomDoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\VoiceMessage\Internal\FfprobeHealthCheck;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;

/** Exposes voice-message probe binary diagnostics to Packman DoctorChecks. */
#[Internal('Registered with Packman DoctorChecks by VoiceMessagePlugin.')]
final readonly class VoiceMessageDoctorCheck implements DoctorCheck
{
    public function __construct(private FfprobeHealthCheck $ffprobe) {}

    public function key(): string
    {
        return 'chatom-voice-message';
    }

    public function title(): string
    {
        return 'Chatom Voice Message';
    }

    /** @return list<DoctorFinding> */
    public function run(DoctorContext $context): array
    {
        if (! $context->mayProbeStorage()) {
            return [DoctorFinding::ok('VOICE-CONFIG-OK', 'Voice message configuration passed static checks.', slice: 'voice-message.config')];
        }

        [$rawFindings, $available] = $this->ffprobe->check();

        if ($rawFindings === []) {
            return [DoctorFinding::ok('VOICE-OK', 'Voice probe binaries (ffprobe and ffmpeg) are available.', evidence: $available, slice: 'voice-message.ffprobe')];
        }

        return array_map(
            static fn (ChatomDoctorFinding $finding): DoctorFinding => match ($finding->severity) {
                Severity::Error => DoctorFinding::error($finding->code, $finding->message, $finding->remediation, $available, $finding->slice),
                Severity::Warning => DoctorFinding::warning($finding->code, $finding->message, $finding->remediation, $available, $finding->slice),
                Severity::Info => DoctorFinding::ok($finding->code, $finding->message, $finding->remediation, $available, $finding->slice),
            },
            $rawFindings,
        );
    }
}
