<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** `chatom:doctor` slice: voice-message uploads need `ffprobe` to measure the duration. */
#[Internal]
final class FfprobeHealthCheck implements HealthCheck
{
    /** @var array{0: list<DoctorFinding>, 1: array<string, bool>}|null */
    private ?array $cached = null;

    public function code(): string
    {
        return 'voice-message.ffprobe';
    }

    public function slice(Space $space): array
    {
        return $this->cached ??= $this->check();
    }

    /** @return array{0: list<DoctorFinding>, 1: array<string, bool>} */
    public function check(): array
    {
        $findings = [];
        $available = [];
        foreach (['ffprobe', 'ffmpeg'] as $name) {
            $binary = (new ExecutableFinder)->find($name);

            if ($binary !== null) {
                try {
                    $process = new Process([$binary, '-version']);
                    $process->setTimeout(2);
                    $process->run();
                    $works = $process->isSuccessful();
                } catch (Throwable) {
                    $works = false;
                }
            } else {
                $works = false;
            }
            $available[$name] = $works;

            if (! $works) {
                $findings[] = new DoctorFinding(
                    code: $name === 'ffprobe' ? 'VOICE-FFPROBE-001' : 'VOICE-FFMPEG-001',
                    severity: Severity::Warning,
                    slice: $this->code(),
                    message: $name === 'ffprobe'
                        ? 'ffprobe is unavailable; voice-message duration cannot be measured and uploads are rejected.'
                        : 'ffmpeg is unavailable; voice-message waveform extraction is best-effort and will be omitted.',
                    remediation: 'Install working ffmpeg and ffprobe executables on the upload host PATH.',
                );
            }
        }

        return [$findings, $available];
    }
}
