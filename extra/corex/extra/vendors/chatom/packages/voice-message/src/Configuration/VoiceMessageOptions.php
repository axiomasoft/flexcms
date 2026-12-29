<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Configuration;

use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Closed-schema configuration object for `config('chatom-voice-message')`.
 */
#[Api(since: '1.0')]
final readonly class VoiceMessageOptions implements OptionsFactory
{
    /** @var list<string> */
    public const array ALLOWED_KEYS = [
        'probe',
        'waveform',
    ];

    /** @var list<string> */
    private const array PROBE_KEYS = [
        'timeout_seconds',
        'max_bytes',
    ];

    /** @var list<string> */
    private const array WAVEFORM_KEYS = [
        'peaks',
        'max_seconds',
    ];

    public function __construct(
        public float $probeTimeoutSeconds,
        public int $probeMaxBytes,
        public int $waveformPeaks,
        public int $waveformMaxSeconds,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromArray(array $config, string $path = 'chatom-voice-message'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, self::ALLOWED_KEYS, $path);

        $timeoutSeconds = 15.0;
        $maxBytes = 26_214_400;
        if (array_key_exists('probe', $config)) {
            if (! is_array($config['probe'])) {
                $validator->add($path.'.probe', 'must be an array');
            } else {
                $validator->rejectUnknownKeys($config['probe'], self::PROBE_KEYS, $path.'.probe');

                if (array_key_exists('timeout_seconds', $config['probe'])) {
                    $parsedTimeout = self::parseFloat($config['probe']['timeout_seconds']);
                    if ($parsedTimeout === null || $parsedTimeout < 0.05 || $parsedTimeout > 15.0) {
                        $validator->add($path.'.probe.timeout_seconds', 'must be a number between 0.05 and 15.0');
                    } else {
                        $timeoutSeconds = $parsedTimeout;
                    }
                }

                if (array_key_exists('max_bytes', $config['probe'])) {
                    $parsedBytes = self::parseInt($config['probe']['max_bytes']);
                    if ($parsedBytes === null || $parsedBytes < 1) {
                        $validator->add($path.'.probe.max_bytes', 'must be a positive integer');
                    } else {
                        $maxBytes = $parsedBytes;
                    }
                }
            }
        }

        $peaks = 64;
        $maxSeconds = 300;
        if (array_key_exists('waveform', $config)) {
            if (! is_array($config['waveform'])) {
                $validator->add($path.'.waveform', 'must be an array');
            } else {
                $validator->rejectUnknownKeys($config['waveform'], self::WAVEFORM_KEYS, $path.'.waveform');

                if (array_key_exists('peaks', $config['waveform'])) {
                    $parsedPeaks = self::parseInt($config['waveform']['peaks']);
                    if ($parsedPeaks === null || $parsedPeaks < 1 || $parsedPeaks > 1024) {
                        $validator->add($path.'.waveform.peaks', 'must be an integer between 1 and 1024');
                    } else {
                        $peaks = $parsedPeaks;
                    }
                }

                if (array_key_exists('max_seconds', $config['waveform'])) {
                    $parsedMaxSeconds = self::parseInt($config['waveform']['max_seconds']);
                    if ($parsedMaxSeconds === null || $parsedMaxSeconds < 1 || $parsedMaxSeconds > 300) {
                        $validator->add($path.'.waveform.max_seconds', 'must be an integer between 1 and 300');
                    } else {
                        $maxSeconds = $parsedMaxSeconds;
                    }
                }
            }
        }

        $validator->failIfAny();

        return new self(
            probeTimeoutSeconds: $timeoutSeconds,
            probeMaxBytes: $maxBytes,
            waveformPeaks: $peaks,
            waveformMaxSeconds: $maxSeconds,
        );
    }

    private static function parseFloat(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value) && (! is_string($value) || ! is_numeric($value))) {
            return null;
        }

        $float = (float) $value;

        return is_finite($float) ? $float : null;
    }

    private static function parseInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $normalized = $value === '-0' ? '0' : (string) preg_replace('/^(-?)0+(\d)/', '$1$2', $value);
            $parsed = (int) $value;

            return (string) $parsed === $normalized ? $parsed : null;
        }

        return null;
    }
}
