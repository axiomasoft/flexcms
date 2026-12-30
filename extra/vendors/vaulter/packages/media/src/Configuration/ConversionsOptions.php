<?php

declare(strict_types=1);

namespace Vaulter\Media\Configuration;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Config\Laravel\ConfigurationValidator;
use Vaulter\Media\Contracts\Conversions\ConversionDriver;
use Vaulter\Media\Conversions\ConversionSpec;
use Vaulter\Media\Conversions\GdConversionDriver;
use Vaulter\Media\Enums\Conversions\ConversionFit;
use Vaulter\Media\Enums\Conversions\ImageFormat;

/**
 * Immutable image conversion & preset configuration under `vaulter-media.conversions`.
 */
#[Api(since: '1.0')]
final readonly class ConversionsOptions
{
    /**
     * @param class-string<ConversionDriver> $driver
     * @param array<string, ConversionSpec>  $presets
     */
    #[Internal]
    public function __construct(
        public string $driver = GdConversionDriver::class,
        public bool $autoGenerateOnAttach = false,
        public ?string $queue = null,
        public int $maxSourceBytes = 33_554_432,
        public int $maxSourcePixels = 25_000_000,
        public array $presets = [],
    ) {}

    #[Internal]
    public static function fromArray(ConfigurationValidator $validator, mixed $raw, string $path): self
    {
        if (!is_array($raw)) {
            $validator->add(path: $path, message: 'must be an array.');

            return new self;
        }

        $validator->rejectUnknownKeys(
            $raw,
            ['driver', 'auto_generate_on_attach', 'queue', 'max_source_bytes', 'max_source_pixels', 'presets'],
            $path,
        );

        $driver = MediaOptions::validateImplementation(
            $validator,
            $raw['driver'] ?? GdConversionDriver::class,
            ConversionDriver::class,
            $path.'.driver',
            GdConversionDriver::class,
        );

        $rawAuto = $raw['auto_generate_on_attach'] ?? false;
        if (!is_bool($rawAuto)) {
            $validator->add(path: $path.'.auto_generate_on_attach', message: 'must be a boolean.');
            $rawAuto = false;
        }

        $rawQueue = $raw['queue'] ?? null;
        $queue = null;
        if ($rawQueue !== null && $rawQueue !== '') {
            if (!is_string($rawQueue)) {
                $validator->add(path: $path.'.queue', message: 'must be a non-empty string or null.');
            } else {
                $queue = $rawQueue;
            }
        }

        $maxBytes = self::parsePositiveInt($validator, $raw['max_source_bytes'] ?? 33_554_432, $path.'.max_source_bytes', 33_554_432);
        $maxPixels = self::parsePositiveInt($validator, $raw['max_source_pixels'] ?? 25_000_000, $path.'.max_source_pixels', 25_000_000);
        $presets = self::parsePresets($validator, $raw['presets'] ?? [], $path.'.presets');

        return new self(
            driver: $driver,
            autoGenerateOnAttach: $rawAuto,
            queue: $queue,
            maxSourceBytes: $maxBytes,
            maxSourcePixels: $maxPixels,
            presets: $presets,
        );
    }

    private static function parsePositiveInt(ConfigurationValidator $validator, mixed $value, string $path, int $default): int
    {
        if (is_int($value) ? $value > 0 : (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/D', $value) === 1)) {
            return (int) $value;
        }

        $validator->add(path: $path, message: 'must be a positive integer.');

        return $default;
    }

    /** @return array<string, ConversionSpec> */
    private static function parsePresets(ConfigurationValidator $validator, mixed $raw, string $path): array
    {
        if (!is_array($raw)) {
            $validator->add(path: $path, message: 'must be an array of named conversion presets.');

            return [];
        }

        $presets = [];
        foreach ($raw as $name => $definition) {
            if (!is_string($name) || $name === '' || strlen($name) > 64 || preg_match('/^[a-z0-9][a-z0-9_.-]*$/D', $name) !== 1) {
                $validator->add(path: $path.'.'.(string) $name, message: 'preset name must match /^[a-z0-9][a-z0-9_.-]*$/ (max 64 chars).');

                continue;
            }
            if (!is_array($definition)) {
                $validator->add(path: $path.'.'.$name, message: 'must be an array.');

                continue;
            }

            $presetPath = $path.'.'.$name;
            $validator->rejectUnknownKeys(
                $definition,
                ['width', 'height', 'fit', 'format', 'quality', 'collections', 'responsive_widths', 'queued'],
                $presetPath,
            );

            $spec = new ConversionSpec($name);

            if (array_key_exists('width', $definition) && $definition['width'] !== null) {
                if (is_int($definition['width']) && $definition['width'] > 0) {
                    $spec->width($definition['width']);
                } else {
                    $validator->add(path: $presetPath.'.width', message: 'must be a positive integer or null.');
                }
            }

            if (array_key_exists('height', $definition) && $definition['height'] !== null) {
                if (is_int($definition['height']) && $definition['height'] > 0) {
                    $spec->height($definition['height']);
                } else {
                    $validator->add(path: $presetPath.'.height', message: 'must be a positive integer or null.');
                }
            }

            if (array_key_exists('fit', $definition)) {
                $fit = is_string($definition['fit']) ? ConversionFit::tryFrom($definition['fit']) : null;
                if ($fit === null) {
                    $validator->add(path: $presetPath.'.fit', message: 'must be contain, cover, crop, or scale.');
                } else {
                    $spec->fit($fit);
                }
            }

            if (array_key_exists('format', $definition)) {
                $format = is_string($definition['format']) ? ImageFormat::tryFrom($definition['format']) : null;
                if ($format === null) {
                    $validator->add(path: $presetPath.'.format', message: 'must be original, jpeg, png, webp, or avif.');
                } else {
                    $spec->format($format);
                }
            }

            if (array_key_exists('quality', $definition)) {
                if (is_int($definition['quality']) && $definition['quality'] >= 1 && $definition['quality'] <= 100) {
                    $spec->quality($definition['quality']);
                } else {
                    $validator->add(path: $presetPath.'.quality', message: 'must be an integer between 1 and 100.');
                }
            }

            if (array_key_exists('collections', $definition)) {
                if (!is_array($definition['collections'])) {
                    $validator->add(path: $presetPath.'.collections', message: 'must be a list of collection names.');
                } else {
                    $collections = [];
                    foreach ($definition['collections'] as $col) {
                        if (is_string($col) && $col !== '') {
                            $collections[] = $col;
                        } else {
                            $validator->add(path: $presetPath.'.collections', message: 'every collection name must be a non-empty string.');
                        }
                    }
                    $spec->onlyCollections($collections);
                }
            }

            if (array_key_exists('responsive_widths', $definition)) {
                if (!is_array($definition['responsive_widths'])) {
                    $validator->add(path: $presetPath.'.responsive_widths', message: 'must be a list of positive integers.');
                } else {
                    $widths = [];
                    foreach ($definition['responsive_widths'] as $w) {
                        if (is_int($w) && $w > 0) {
                            $widths[] = $w;
                        } else {
                            $validator->add(path: $presetPath.'.responsive_widths', message: 'every responsive width must be a positive integer.');
                        }
                    }
                    $spec->responsiveWidths($widths);
                }
            }

            if (array_key_exists('queued', $definition)) {
                if (is_bool($definition['queued'])) {
                    $spec->queued($definition['queued']);
                } else {
                    $validator->add(path: $presetPath.'.queued', message: 'must be a boolean.');
                }
            }

            $presets[$name] = $spec;
        }

        return $presets;
    }
}
