<?php

declare(strict_types=1);

namespace Chatom\Attachments\Configuration;

use Chatom\Storage\Enums\MediaKind;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Closed-schema configuration object for `config('chatom-attachments')`.
 */
#[Api(since: '1.0')]
final readonly class AttachmentsOptions implements OptionsFactory
{
    /** @var list<string> */
    public const array ALLOWED_KEYS = [
        'unsafe_unbounded',
        'disk',
        'allowed_types',
        'max_size',
    ];

    /**
     * @param  list<string>  $allowedTypes
     * @param  array<string, int>  $maxSize
     */
    public function __construct(
        public bool $unsafeUnbounded,
        public ?string $disk,
        public array $allowedTypes,
        public array $maxSize,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromArray(array $config, string $path = 'chatom-attachments'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, self::ALLOWED_KEYS, $path);

        $unsafeUnbounded = false;
        if (array_key_exists('unsafe_unbounded', $config)) {
            $parsedBool = self::parseBool($config['unsafe_unbounded']);
            if ($parsedBool === null) {
                $validator->add($path.'.unsafe_unbounded', 'must be a boolean');
            } else {
                $unsafeUnbounded = $parsedBool;
            }
        }

        $disk = null;
        if (array_key_exists('disk', $config) && $config['disk'] !== null) {
            if (! is_string($config['disk']) || trim($config['disk']) === '') {
                $validator->add($path.'.disk', 'must be null or a non-empty string');
            } else {
                $disk = $config['disk'];
            }
        }

        $validKinds = array_column(MediaKind::cases(), 'value');
        $allowedTypes = [];
        if (array_key_exists('allowed_types', $config)) {
            if (! is_array($config['allowed_types'])) {
                $validator->add($path.'.allowed_types', 'must be a list of media kind strings');
            } else {
                foreach ($config['allowed_types'] as $index => $kind) {
                    if (! is_string($kind) || ! in_array($kind, $validKinds, true)) {
                        $validator->add($path.'.allowed_types.'.$index, 'must be a valid MediaKind');
                    } else {
                        $allowedTypes[] = $kind;
                    }
                }
            }
        }

        $maxSize = ['default' => 26_214_400];
        if (array_key_exists('max_size', $config)) {
            if (! is_array($config['max_size'])) {
                $validator->add($path.'.max_size', 'must be an array of integer limits');
            } else {
                $validSizeKeys = ['default', ...$validKinds];
                $parsedSizes = [];
                foreach ($config['max_size'] as $key => $limit) {
                    if (! is_string($key) || ! in_array($key, $validSizeKeys, true)) {
                        $validator->add($path.'.max_size.'.$key, 'unknown attachment size limit key');

                        continue;
                    }

                    $parsedLimit = self::parseInt($limit);
                    if ($parsedLimit === null || $parsedLimit < 1 || $parsedLimit > 10_737_418_240) {
                        $validator->add($path.'.max_size.'.$key, 'must be an integer between 1 and 10737418240');

                        continue;
                    }

                    $parsedSizes[$key] = $parsedLimit;
                }

                if (! array_key_exists('default', $parsedSizes)) {
                    $validator->add($path.'.max_size.default', 'is required');
                } else {
                    $maxSize = $parsedSizes;
                }
            }
        }

        $validator->failIfAny();

        return new self(
            unsafeUnbounded: $unsafeUnbounded,
            disk: $disk,
            allowedTypes: $allowedTypes,
            maxSize: $maxSize,
        );
    }

    private static function parseBool(mixed $value): ?bool
    {
        return match (true) {
            is_bool($value) => $value,
            in_array($value, [1, '1', 'true'], true) => true,
            in_array($value, [0, '0', 'false'], true) => false,
            default => null,
        };
    }

    private static function parseInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $int = filter_var($value, FILTER_VALIDATE_INT);

            return is_int($int) ? $int : null;
        }

        return null;
    }
}
