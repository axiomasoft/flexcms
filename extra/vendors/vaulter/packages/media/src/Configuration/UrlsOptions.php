<?php

declare(strict_types=1);

namespace Vaulter\Media\Configuration;

use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Config\Laravel\ConfigurationValidator;
use Vaulter\Media\Attachments\DefaultMediaUrlResolver;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;

/**
 * Immutable URL resolution configuration under `vaulter-media.urls`.
 */
#[Api(since: '1.0')]
final readonly class UrlsOptions
{
    /** @param class-string<MediaUrlResolver> $resolver */
    #[Internal]
    public function __construct(
        public string $resolver = DefaultMediaUrlResolver::class,
        public int $defaultTemporaryTtlSeconds = 900,
        public bool $preferTemporary = false,
        public ?string $routeName = null,
    ) {}

    #[Internal]
    public static function fromArray(ConfigurationValidator $validator, mixed $raw, string $path): self
    {
        if (!is_array($raw)) {
            $validator->add(path: $path, message: 'must be an array.');

            return new self;
        }

        $validator->rejectUnknownKeys($raw, ['resolver', 'default_temporary_ttl_seconds', 'prefer_temporary', 'route_name'], $path);

        $resolver = MediaOptions::validateImplementation(
            $validator,
            $raw['resolver'] ?? DefaultMediaUrlResolver::class,
            MediaUrlResolver::class,
            $path.'.resolver',
            DefaultMediaUrlResolver::class,
        );

        $rawTtl = $raw['default_temporary_ttl_seconds'] ?? 900;
        if (is_int($rawTtl) ? $rawTtl > 0 : (is_string($rawTtl) && preg_match('/^[1-9][0-9]{0,9}$/D', $rawTtl) === 1)) {
            $ttl = (int) $rawTtl;
        } else {
            $validator->add(path: $path.'.default_temporary_ttl_seconds', message: 'must be a positive integer.');
            $ttl = 900;
        }

        $rawPrefer = $raw['prefer_temporary'] ?? false;
        if (!is_bool($rawPrefer)) {
            $validator->add(path: $path.'.prefer_temporary', message: 'must be a boolean.');
            $rawPrefer = false;
        }

        $rawRoute = $raw['route_name'] ?? null;
        $routeName = null;
        if ($rawRoute !== null && $rawRoute !== '') {
            if (!is_string($rawRoute)) {
                $validator->add(path: $path.'.route_name', message: 'must be a non-empty string or null.');
            } else {
                $routeName = $rawRoute;
            }
        }

        return new self(
            resolver: $resolver,
            defaultTemporaryTtlSeconds: $ttl,
            preferTemporary: $rawPrefer,
            routeName: $routeName,
        );
    }
}
