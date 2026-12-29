<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Testing;

use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Internal\Probes\FfprobeMediaProbe;
use Illuminate\Http\UploadedFile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Deterministic stand-in for {@see FfprobeMediaProbe} so the suite exercises
 * the voice-message slice WITHOUT ffprobe/ffmpeg binaries. The test harness registers it as the
 * MediaProbe of MediaKind::Voice: for a Voice upload it returns a fixed `duration_ms`
 * (18342) plus a canned `waveform_peaks` envelope (+ `waveform_version` 1), for any
 * other type it passes the metadata through untouched — matching the real probe's
 * contract exactly, only with canned measurements.
 *
 * Lives in src/ (not tests/) on purpose: the root test harness must be able to
 * bind it without depending on the package's own dev autoload.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
class FakeMediaProbe implements MediaProbe
{
    /**
     * The canned duration a faked Voice probe reports, in milliseconds.
     */
    public const int DURATION_MS = 18342;

    /**
     * The canned waveform format version, mirroring the real probe.
     */
    public const int WAVEFORM_VERSION = 1;

    /**
     * The canned peak envelope a faked Voice probe reports: exactly 64 ints in the
     * 0..100 range (the default bucket count), so tests can assert the shape without
     * any binary present.
     *
     * @var list<int>
     */
    public const array WAVEFORM_PEAKS = [
        3, 12, 27, 41, 58, 66, 72, 80, 88, 95, 91, 84, 77, 69, 60, 52,
        44, 38, 31, 25, 20, 16, 22, 29, 37, 46, 55, 63, 71, 79, 86, 93,
        97, 90, 82, 74, 65, 57, 49, 42, 35, 28, 23, 18, 14, 10, 17, 24,
        33, 43, 53, 62, 70, 78, 85, 92, 96, 89, 81, 73, 64, 50, 30, 8,
    ];

    public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
    {
        if ($kind !== MediaKind::Voice) {
            return $current;
        }

        return new MediaProbeResult([
            ...$current->facts,
            'duration_ms' => self::DURATION_MS,
            'waveform_peaks' => self::WAVEFORM_PEAKS,
            'waveform_version' => self::WAVEFORM_VERSION,
        ]);
    }
}
