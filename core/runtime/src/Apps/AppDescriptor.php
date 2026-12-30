<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Apps;

use InvalidArgumentException;
use Tenant\Enums\IsolationMode;

/**
 * Canonical App entity descriptor (ADR-001, K03).
 *
 * Deployment topology is installation-wide (RuntimeTopology), never per app.
 * Slug is DNS- and wire-safe (<= 48 chars so `<wire_prefix>_wire_commands` stays <= 63 chars).
 */
final readonly class AppDescriptor
{
    public const string SLUG_PATTERN = '/\A[a-z](?:[a-z0-9]|-(?=[a-z0-9])){1,47}\z/D';

    /**
     * @param  list<string>  $modules
     * @param  class-string|null  $settingsDtoClass
     */
    public function __construct(
        public string $appId,
        public string $slug,
        public string $title,
        public IsolationMode $isolationMode,
        public array $modules = [],
        public ?string $settingsDtoClass = null,
        public bool $isActive = true,
    ) {
        if (trim($this->appId) === '') {
            throw new InvalidArgumentException('AppDescriptor appId must be non-empty.');
        }

        if (preg_match(self::SLUG_PATTERN, $this->slug) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'AppDescriptor slug "%s" must match DNS/wire-safe lowercase pattern (2..48 chars).',
                $this->slug,
            ));
        }

        if (trim($this->title) === '') {
            throw new InvalidArgumentException('AppDescriptor title must be non-empty.');
        }

        foreach ($this->modules as $module) {
            if ($module === '') {
                throw new InvalidArgumentException('AppDescriptor module names must be non-empty strings.');
            }
        }
    }

    /**
     * Canonical SQL/table prefix derived from slug (`replace(slug, '-', '_')`).
     */
    public function wirePrefix(): string
    {
        return str_replace('-', '_', $this->slug);
    }

    /**
     * Rejects pairs like `a-b` and `a_b` that normalize to the same wire prefix.
     *
     * @param  list<string>  $slugs
     */
    public static function assertNoWirePrefixCollision(array $slugs): void
    {
        /** @var array<string, string> $seen */
        $seen = [];
        foreach ($slugs as $slug) {
            if ($slug === '') {
                throw new InvalidArgumentException('App slug must be non-empty.');
            }
            $prefix = str_replace('-', '_', strtolower($slug));
            if (isset($seen[$prefix]) && $seen[$prefix] !== $slug) {
                throw new InvalidArgumentException(sprintf(
                    'App identifier wire-prefix collision between "%s" and "%s" (both normalize to "%s").',
                    $seen[$prefix],
                    $slug,
                    $prefix,
                ));
            }
            $seen[$prefix] = $slug;
        }
    }
}
