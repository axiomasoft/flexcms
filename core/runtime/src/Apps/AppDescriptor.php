<?php

declare(strict_types=1);

namespace Flex\Runtime\Apps;

use Flex\Kernel\Support\Slug;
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
    public const string SLUG_PATTERN = Slug::APP_WIRE_PATTERN;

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
        return Slug::toWirePrefix($this->slug);
    }

    /**
     * Rejects pairs like `a-b` and `a_b` that normalize to the same wire prefix.
     *
     * @param  list<string>  $slugs
     */
    public static function assertNoWirePrefixCollision(array $slugs): void
    {
        Slug::assertNoWirePrefixCollision($slugs);
    }
}
