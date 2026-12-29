<?php

declare(strict_types=1);

namespace Chatom\Configuration;

use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Closed-schema root configuration object for `config('chatom')`.
 *
 * Rejects typos and unowned root keys eagerly via Packman's ConfigurationValidator
 * while section compilers validate individual feature subtrees.
 */
#[Api(since: '1.0')]
final readonly class ChatomOptions implements OptionsFactory
{
    /** @var list<string> */
    public const array ALLOWED_KEYS = [
        'actors',
        'audit',
        'broadcasting',
        'channel_types',
        'content_filters',
        'default_space',
        'drivers',
        'extra_data',
        'http',
        'ids',
        'messages',
        'migrations',
        'models',
        'operations',
        'pagination',
        'plugins',
        'presence',
        'push',
        'route',
        'search_projection',
        'spaces',
        'table_names',
        'tenancy',
        'unsafe',
        'wire',
    ];

    /** @var list<string> */
    private const array ARRAY_SECTIONS = [
        'actors',
        'audit',
        'broadcasting',
        'channel_types',
        'content_filters',
        'drivers',
        'extra_data',
        'http',
        'ids',
        'messages',
        'migrations',
        'models',
        'operations',
        'pagination',
        'plugins',
        'presence',
        'push',
        'route',
        'search_projection',
        'spaces',
        'table_names',
        'tenancy',
        'unsafe',
        'wire',
    ];

    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ?string $defaultSpace,
        public array $raw,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromArray(array $config, string $path = 'chatom'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, self::ALLOWED_KEYS, $path);

        $defaultSpace = $config['default_space'] ?? null;
        if ($defaultSpace !== null && (! is_string($defaultSpace) || trim($defaultSpace) === '')) {
            $validator->add($path.'.default_space', 'must be null or a non-empty string');
            $defaultSpace = null;
        }

        foreach (self::ARRAY_SECTIONS as $section) {
            if (array_key_exists($section, $config) && ! is_array($config[$section])) {
                $validator->add($path.'.'.$section, 'must be an array');
            }
        }

        $validator->failIfAny();

        /** @var array<string, mixed> $normalized */
        $normalized = $config;

        return new self(
            defaultSpace: is_string($defaultSpace) ? $defaultSpace : null,
            raw: $normalized,
        );
    }
}
