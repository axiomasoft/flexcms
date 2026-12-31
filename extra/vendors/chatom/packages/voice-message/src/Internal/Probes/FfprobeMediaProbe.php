<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal\Probes;

use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Exceptions\MediaProbeUnavailableException;
use Chatom\VoiceMessage\Internal\Settings\VoiceProbeSettings;
use Chatom\VoiceMessage\Internal\Settings\VoiceWaveformSettings;
use Closure;
use finfo;
use Illuminate\Http\UploadedFile;
use JsonException;
use Packman\Attributes\Internal;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Server-authoritative media probe for voice-message attachments (axiomasoft/chatom-voice-message). It shells
 * out to `ffprobe` on the raw uploaded file for a measured `duration_ms` (plus the
 * detected codec), then to `ffmpeg` to distil a compact WAVEFORM PEAK envelope
 * (`waveform_peaks`) the voice-message renderer scrubs — so both the bubble length and
 * the waveform are facts the client could never have faked.
 *
 * Only MediaKind::Voice is handled; any other type passes through untouched
 * (a probe is only called for its registered kind, but it stays inert for any other).
 *
 * REQUIRED-vs-BEST-EFFORT failure split (config-honesty):
 *   - DURATION is REQUIRED. If ffprobe is absent or fails on a Voice file the probe
 *     THROWS a MediaProbeUnavailableException — it never fabricates a duration.
 *   - WAVEFORM is BEST-EFFORT. If ffmpeg is absent or the decode/peak step fails we
 *     simply OMIT `waveform_peaks`/`waveform_version` and continue with duration.
 *     We NEVER emit fake/zero peaks to fake success, and a missing ffmpeg must not
 *     fail an upload whose duration probed fine.
 *
 * Waveform extraction runs synchronously at upload for short, size-capped
 * audio messages; it uses the uploaded file while that file is still available.
 */
#[Internal]
final readonly class FfprobeMediaProbe implements MediaProbe
{
    /**
     * How long a single ffprobe/ffmpeg invocation may run before it is failed.
     */
    public function __construct(
        private VoiceProbeSettings $probe,
        private VoiceWaveformSettings $waveform,
    ) {}

    private const int MAX_PROBE_OUTPUT_BYTES = 65536;

    /**
     * The bump this waveform format carries in meta, so a future re-encode of the
     * envelope shape stays distinguishable on read-back.
     */
    private const int WAVEFORM_VERSION = 1;

    /**
     * The mono PCM sample rate we decode at — modest on purpose: peak envelopes are
     * coarse, so 8 kHz is plenty and keeps the decode cheap.
     */
    private const int WAVEFORM_SAMPLE_RATE = 8000;

    /**
     * Explicit allowlist of non-playlist audio MIME types accepted for ffprobe/ffmpeg inspection.
     * Excludes playlist formats (audio/x-mpegurl, audio/mpegurl, audio/vnd.apple.mpegurl, audio/x-scpls).
     *
     * @var list<string>
     */
    private const array ALLOWED_AUDIO_MIMES = [
        'audio/ogg',
        'audio/opus',
        'audio/mpeg',
        'audio/mp3',
        'audio/mp4',
        'audio/x-m4a',
        'audio/mp4a-latm',
        'audio/webm',
        'audio/wav',
        'audio/x-wav',
        'audio/flac',
        'audio/x-flac',
        'audio/aac',
        'audio/x-aac',
        'audio/amr',
        'audio/3gpp',
        'audio/3gpp2',
        'audio/aiff',
        'audio/x-aiff',
        'audio/x-caf',
    ];

    /**
     * Explicit allowlist of single-container non-playlist FFmpeg audio demuxers.
     * Rejects playlist/meta demuxers such as hls, applehttp, concat, dash, sbg, and tty.
     *
     * @var list<string>
     */
    private const array ALLOWED_DEMUXERS = [
        'ogg',
        'mp3',
        'mov',
        'mp4',
        'm4a',
        '3gp',
        '3g2',
        'mj2',
        'matroska',
        'webm',
        'wav',
        'flac',
        'aac',
        'amr',
        'caf',
        'aiff',
    ];

    /**
     * The full-scale amplitude of signed 16-bit PCM, used to normalize peaks 0..100.
     */
    private const int PCM_S16_MAX = 32768;

    public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
    {
        if ($kind !== MediaKind::Voice) {
            return $current;
        }

        $path = $this->guard($file);

        // REQUIRED: a failed duration probe throws and aborts the upload.
        ['meta' => $probed, 'format' => $demuxer] = $this->measure(path: $path);

        // BEST-EFFORT: peaks are added only when ffmpeg decodes cleanly; on any
        // failure this returns [] and the upload proceeds with duration alone.
        $waveform = $this->waveform(path: $path, demuxer: $demuxer);

        return new MediaProbeResult([...$current->facts, ...$probed, ...$waveform]);
    }

    private function guard(UploadedFile $file): string
    {
        $path = $file->getPathname();
        $real = realpath($path);

        if ($real === false || ! is_file($real) || is_link($path)) {
            throw MediaProbeUnavailableException::inputRejected('probe_not_regular_file');
        }

        $roots = [sys_get_temp_dir(), (string) ini_get('upload_tmp_dir')];
        $within = false;
        foreach ($roots as $root) {
            $resolved = $root === '' ? false : realpath($root);

            if ($resolved !== false && str_starts_with($real, rtrim($resolved, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                $within = true;

                break;
            }
        }

        if (! $within) {
            throw MediaProbeUnavailableException::inputRejected('probe_path_outside_temp');
        }
        $mime = new finfo(FILEINFO_MIME_TYPE)->file($real);

        if (! is_string($mime) || ! in_array(strtolower($mime), self::ALLOWED_AUDIO_MIMES, true)) {
            throw MediaProbeUnavailableException::inputRejected('probe_mime_mismatch');
        }
        $size = filesize($real);

        if ($size === false || $size > $this->probe->maxBytes) {
            throw MediaProbeUnavailableException::inputRejected('probe_input_too_large');
        }

        return $real;
    }

    private function failureReason(string $reason, string $path): string
    {
        return substr(str_replace($path, '<input>', trim($reason)), 0, 200);
    }

    /** @return Closure(string, string): void */
    private function boundedOutput(int $maxOutputBytes, string $reason, bool &$acceptingOutput): Closure
    {
        $outputBytes = 0;

        return static function (string $type, string $buffer) use (&$outputBytes, &$acceptingOutput, $maxOutputBytes, $reason): void {
            if (! $acceptingOutput) {
                return;
            }
            $outputBytes += strlen($buffer);

            if ($outputBytes > $maxOutputBytes) {
                throw new RuntimeException($reason);
            }
        };
    }

    /**
     * Run ffprobe against the file and return the measured facts plus verified demuxer name,
     * or throw when the binary is missing or the probe fails / yields an unsafe format or no usable duration.
     *
     * @return array{meta: array<string, mixed>, format: string}
     */
    private function measure(string $path): array
    {
        $binary = (new ExecutableFinder)->find('ffprobe');

        if ($binary === null) {
            throw MediaProbeUnavailableException::binaryMissing();
        }

        $process = new Process([
            $binary,
            '-v', 'error',
            '-protocol_whitelist', 'file',
            '-select_streams', 'a:0',
            '-show_entries', 'format=format_name,duration:stream=codec_name',
            '-of', 'json',
            'file:'.$path,
        ]);
        $process->setTimeout($this->timeoutSeconds());

        $acceptingOutput = true;

        try {
            $process->run($this->boundedOutput(self::MAX_PROBE_OUTPUT_BYTES, 'probe output exceeded its byte limit', $acceptingOutput));
        } catch (ProcessTimedOutException) {
            throw MediaProbeUnavailableException::probeFailed(reason: 'probe exceeded the timeout ('.$this->timeoutSeconds().' seconds)');
        } catch (Throwable $exception) {
            throw MediaProbeUnavailableException::probeFailed(reason: $this->failureReason($exception->getMessage(), $path));
        } finally {
            // stop() reads pending output; cleanup must not invoke the failed limit again.
            $acceptingOutput = false;
            $process->stop(0);
        }

        if (! $process->isSuccessful()) {
            throw MediaProbeUnavailableException::probeFailed(
                reason: $this->failureReason($process->getErrorOutput() !== '' ? $process->getErrorOutput() : 'non-zero exit', $path),
            );
        }

        return $this->parse(output: $process->getOutput());
    }

    /**
     * Parse ffprobe's JSON into the metadata shape and verified demuxer. A missing/disallowed
     * format_name or missing/non-numeric duration is a probe failure — we do not guess.
     *
     * @return array{meta: array<string, mixed>, format: string}
     */
    private function parse(string $output): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($output, associative: true, depth: 16, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw MediaProbeUnavailableException::probeFailed(reason: 'invalid json in ffprobe output');
        }

        $format = is_array($decoded) && is_array($decoded['format'] ?? null) ? $decoded['format'] : [];
        $demuxer = $this->verifiedDemuxer(formatName: $format['format_name'] ?? null);
        $duration = $format['duration'] ?? null;

        if (! is_numeric($duration)) {
            throw MediaProbeUnavailableException::probeFailed(reason: 'no duration in ffprobe output');
        }

        $milliseconds = round((float) $duration * 1000);

        if ((float) $duration < 0 || ! is_finite($milliseconds) || $milliseconds < 0 || $milliseconds >= (float) PHP_INT_MAX) {
            throw MediaProbeUnavailableException::probeFailed(reason: 'invalid duration in ffprobe output');
        }

        $meta = ['duration_ms' => (int) $milliseconds];

        $codec = $this->firstCodec(decoded: is_array($decoded) && ! array_is_list($decoded) ? $decoded : []);

        if ($codec !== null) {
            $meta['codec'] = $codec;
        }

        return ['meta' => $meta, 'format' => $demuxer];
    }

    /**
     * Validate every comma-separated demuxer token reported by ffprobe against the strict allowlist
     * and return the primary safe demuxer name to pass via `-f` to ffmpeg.
     */
    private function verifiedDemuxer(mixed $formatName): string
    {
        if (! is_string($formatName) || trim($formatName) === '') {
            throw MediaProbeUnavailableException::probeFailed(reason: 'no format_name in ffprobe output');
        }

        $tokens = array_map(
            static fn (string $token): string => strtolower(trim($token)),
            explode(',', $formatName),
        );

        foreach ($tokens as $token) {
            if ($token === '' || ! in_array($token, self::ALLOWED_DEMUXERS, true)) {
                throw MediaProbeUnavailableException::inputRejected('probe_format_not_allowed');
            }
        }

        return $tokens[0];
    }

    /**
     * The codec name of the first stream, when ffprobe reported one.
     *
     * @param  array<array-key, mixed>  $decoded
     */
    private function firstCodec(array $decoded): ?string
    {
        $streams = is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [];
        $first = is_array($streams[0] ?? null) ? $streams[0] : [];
        $codec = $first['codec_name'] ?? null;

        return is_string($codec) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $codec) === 1 ? $codec : null;
    }

    /**
     * BEST-EFFORT peak envelope. Decodes the clip to mono s16le PCM via ffmpeg and
     * downsamples it into the configured bucket count. Returns the meta fragment
     * `['waveform_peaks' => int[], 'waveform_version' => 1]` on success, or an empty
     * array on ANY failure (ffmpeg missing, non-zero exit, empty/odd output) — the
     * caller then keeps duration and simply omits the waveform. Never throws, never
     * fabricates.
     *
     * @return array<string, mixed>
     */
    private function waveform(string $path, string $demuxer): array
    {
        $binary = (new ExecutableFinder)->find('ffmpeg');

        if ($binary === null) {
            return [];
        }

        // Bound the DECODED output with -t: ffmpeg decodes faster than realtime, so
        // without a duration cap a small, highly-compressed but hours-long clip would
        // emit an unbounded PCM stream that getOutput()+unpack() explode into a
        // multi-GB PHP array — OOMing this SYNCHRONOUS upload worker. -t caps the
        // decoded seconds deterministically regardless of container/compression;
        // peaks then cover at most the first max_seconds of the note (acceptable
        // degradation for an over-long clip; the wall-clock timeout is a backstop).
        $maxSeconds = $this->waveform->maxSeconds;

        $process = new Process([
            $binary,
            '-v', 'error',
            '-nostdin',
            '-protocol_whitelist', 'file',
            '-f', $demuxer,
            '-i', 'file:'.$path,
            '-map', '0:a:0',
            '-vn',
            '-sn',
            '-dn',
            '-ac', '1',
            '-ar', (string) self::WAVEFORM_SAMPLE_RATE,
            '-t', (string) $maxSeconds,
            '-f', 's16le',
            '-',
        ]);
        $process->setTimeout($this->timeoutSeconds());

        $maxOutputBytes = $maxSeconds * self::WAVEFORM_SAMPLE_RATE * 2 + 8192;
        $acceptingOutput = true;

        try {
            $process->run($this->boundedOutput($maxOutputBytes, 'waveform output exceeded its byte limit', $acceptingOutput));
        } catch (Throwable) {
            return [];
        } finally {
            $acceptingOutput = false;
            $process->stop(0);
        }

        if (! $process->isSuccessful()) {
            return [];
        }

        $peaks = $this->peaksFromPcm(pcm: $process->getOutput());

        if ($peaks === []) {
            return [];
        }

        return [
            'waveform_peaks' => $peaks,
            'waveform_version' => self::WAVEFORM_VERSION,
        ];
    }

    /**
     * Distil a signed-16-bit little-endian mono PCM stream into a fixed number of
     * peak buckets, each the normalized (0..100) peak absolute amplitude within it.
     *
     * EDGE: the bucket count is config('chatom-voice-message.waveform.peaks'). A clip with FEWER
     * samples than buckets yields fewer peaks (one per available sample) rather than
     * padded zeros — the renderer treats the array length as the bar count.
     *
     * @return list<int>
     */
    private function peaksFromPcm(string $pcm): array
    {
        $bucketCount = $this->waveform->peaks;

        $bytes = strlen($pcm);

        if ($bytes === 0 || $bytes % 2 !== 0) {
            return [];
        }

        $sampleCount = intdiv($bytes, 2);
        $bucketCount = min($bucketCount, $sampleCount);
        $bucketSize = intdiv($sampleCount, $bucketCount);
        $remainder = $sampleCount % $bucketCount;

        $peaks = [];

        // Walk the bounded PCM buffer directly: unpacking it into a PHP array
        // multiplies memory by tens of bytes for each two-byte sample.
        $offset = 0;
        $carry = 0;
        for ($bucket = 0; $bucket < $bucketCount; $bucket++) {
            // Distribute leftover samples evenly without dropping the last buckets.
            $end = $offset + $bucketSize * 2;
            $carry += $remainder;
            if ($carry >= $bucketCount) {
                $end += 2;
                $carry -= $bucketCount;
            }
            $peak = 0;

            for (; $offset < $end; $offset += 2) {
                $sample = ord($pcm[$offset]) | (ord($pcm[$offset + 1]) << 8);
                // Map the unsigned 16-bit LE value back to its signed magnitude:
                // v in 0..32767 is 0..+32767; v in 32768..65535 is -32768..-1, whose
                // absolute amplitude is 65536 - v. peak = the larger deviation.
                $magnitude = $sample < self::PCM_S16_MAX ? $sample : 65536 - $sample;
                $peak = max($peak, $magnitude);
            }

            $peaks[] = (int) round($peak / self::PCM_S16_MAX * 100);
        }

        return $peaks;
    }

    private function timeoutSeconds(): float
    {
        return $this->probe->timeoutSeconds;
    }
}
