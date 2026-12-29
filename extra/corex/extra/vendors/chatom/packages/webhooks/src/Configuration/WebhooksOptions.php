<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Configuration;

use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Closed-schema configuration object for `config('chatom-webhooks')`.
 */
#[Api(since: '1.0')]
final readonly class WebhooksOptions implements OptionsFactory
{
    /** @var list<string> */
    public const array ALLOWED_KEYS = [
        'egress',
        'models',
        'timeout',
        'lease_seconds',
        'max_attempts',
        'backoff',
        'disable_after_failures',
        'retention_days',
        'replay_window_seconds',
        'rotation_window_seconds',
        'max_redirects',
        'max_body_bytes',
    ];

    /**
     * @param  list<int>  $backoff
     * @param  array<string, string>  $models
     * @param  array<string, mixed>  $egressProfiles
     */
    public function __construct(
        public int $timeout,
        public int $leaseSeconds,
        public int $maxAttempts,
        public array $backoff,
        public int $disableAfterFailures,
        public int $retentionDays,
        public int $replayWindowSeconds,
        public int $rotationWindowSeconds,
        public int $maxRedirects,
        public int $maxBodyBytes,
        public array $models,
        public array $egressProfiles,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromArray(array $config, string $path = 'chatom-webhooks'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, self::ALLOWED_KEYS, $path);

        $timeout = self::intField($config, 'timeout', 10, 1, 120, $path, $validator);
        $leaseSeconds = self::intField($config, 'lease_seconds', 40, 2, 3600, $path, $validator);

        if ($leaseSeconds <= $timeout) {
            $validator->add($path.'.lease_seconds', 'must be greater than timeout');
        }

        $maxAttempts = self::intField($config, 'max_attempts', 5, 1, 100, $path, $validator);
        $disableAfterFailures = self::intField($config, 'disable_after_failures', 10, 1, 1000, $path, $validator);
        $retentionDays = self::intField($config, 'retention_days', 30, 1, 3650, $path, $validator);
        $replayWindowSeconds = self::intField($config, 'replay_window_seconds', 300, 1, 3600, $path, $validator);
        $rotationWindowSeconds = self::intField($config, 'rotation_window_seconds', 86_400, 60, 2_592_000, $path, $validator);
        $maxRedirects = self::intField($config, 'max_redirects', 0, 0, 10, $path, $validator);
        $maxBodyBytes = self::intField($config, 'max_body_bytes', 262_144, 1024, 16_777_216, $path, $validator);

        $backoff = [10, 30, 60, 300];
        if (array_key_exists('backoff', $config)) {
            if (! is_array($config['backoff']) || ! array_is_list($config['backoff']) || $config['backoff'] === []) {
                $validator->add($path.'.backoff', 'must be a non-empty list of integers between 1 and 86400');
            } else {
                $parsed = [];
                foreach ($config['backoff'] as $idx => $seconds) {
                    $parsedSeconds = self::parseInt($seconds);
                    if ($parsedSeconds === null || $parsedSeconds < 1 || $parsedSeconds > 86_400) {
                        $validator->add($path.'.backoff.'.$idx, 'must be an integer between 1 and 86400');
                    } else {
                        $parsed[] = $parsedSeconds;
                    }
                }
                if ($parsed !== []) {
                    $backoff = $parsed;
                }
            }
        }

        $models = [];
        if (array_key_exists('models', $config)) {
            if (! is_array($config['models'])) {
                $validator->add($path.'.models', 'must be a map of entity key to Eloquent Model class');
            } else {
                foreach ($config['models'] as $entity => $class) {
                    if (! is_string($entity) || ! is_string($class) || ! is_a($class, Model::class, true)) {
                        $validator->add($path.'.models.'.$entity, 'must name an Eloquent Model class');
                    } else {
                        $models[$entity] = $class;
                    }
                }
            }
        }

        $egressProfiles = [];
        if (array_key_exists('egress', $config)) {
            if (! is_array($config['egress'])) {
                $validator->add($path.'.egress', 'must be an array');
            } else {
                $validator->rejectUnknownKeys($config['egress'], ['profiles'], $path.'.egress');

                if (array_key_exists('profiles', $config['egress'])) {
                    if (! is_array($config['egress']['profiles'])) {
                        $validator->add($path.'.egress.profiles', 'must be a map of named profiles');
                    } else {
                        foreach ($config['egress']['profiles'] as $name => $profile) {
                            if (! is_string($name) || $name === 'public' || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $name) !== 1) {
                                $validator->add($path.'.egress.profiles.'.$name, 'requires a valid profile name other than public');

                                continue;
                            }

                            if (! is_array($profile)) {
                                $validator->add($path.'.egress.profiles.'.$name, 'must be an array');

                                continue;
                            }

                            $validator->rejectUnknownKeys($profile, ['allowed_private_cidrs', 'allowed_hosts'], $path.'.egress.profiles.'.$name);
                            $egressProfiles[$name] = $profile;
                        }
                    }
                }
            }
        }

        $validator->failIfAny();

        return new self(
            timeout: $timeout,
            leaseSeconds: $leaseSeconds,
            maxAttempts: $maxAttempts,
            backoff: $backoff,
            disableAfterFailures: $disableAfterFailures,
            retentionDays: $retentionDays,
            replayWindowSeconds: $replayWindowSeconds,
            rotationWindowSeconds: $rotationWindowSeconds,
            maxRedirects: $maxRedirects,
            maxBodyBytes: $maxBodyBytes,
            models: $models,
            egressProfiles: $egressProfiles,
        );
    }

    /** @param array<array-key, mixed> $config */
    private static function intField(
        array $config,
        string $key,
        int $default,
        int $min,
        int $max,
        string $path,
        ConfigurationValidator $validator,
    ): int {
        if (! array_key_exists($key, $config)) {
            return $default;
        }

        $value = self::parseInt($config[$key]);
        if ($value === null || $value < $min || $value > $max) {
            $validator->add($path.'.'.$key, "must be an integer between {$min} and {$max}");

            return $default;
        }

        return $value;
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
