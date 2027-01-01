<?php

declare(strict_types=1);

namespace Flex\Sdk\Placements;

use InvalidArgumentException;

/**
 * Backend-driven UI slot contribution (`AppPlacements`, SDK contract) letting native modules, industry
 * verticals and first-party separate-database sibling apps
 * render under one platform shell.
 */
final readonly class AppPlacementDescriptor
{
    private const string PLACEMENT_ID_PATTERN = '/^[a-z][a-z0-9_.-]{2,63}$/D';

    private const string APP_SLUG_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/D';

    private const string ENTRYPOINT_PATTERN = '/^[\x21-\x7E]{1,2048}$/D';

    private const string APP_SLOT_PATTERN = '/^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$/D';

    private const string PERMISSION_KEY_PATTERN = '/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}\.[a-z][a-z0-9_]{1,31}$/D';

    private const string ENTITY_TYPE_KEY_PATTERN = '/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$/D';

    private const string HTTPS_PREFIX = 'https://';

    /**
     * @param  list<string>  $targetEntityTypes  Unique `<domain>.<entity>` keys; optional for entity-scoped slots (empty targets all), empty for global slots
     *
     * @throws InvalidArgumentException when an identifier, entrypoint, guard, target or sort order is invalid
     */
    public function __construct(
        public string $placementId,
        public string $appSlug,
        public PlacementSlot $slot,
        public PlacementSurfaceMode $surfaceMode,
        public string $title,
        public string $entrypoint,
        public ?string $requiredAppSlot = null,
        public ?string $requiredPermission = null,
        public array $targetEntityTypes = [],
        public int $sortOrder = 100,
    ) {
        if (preg_match(self::PLACEMENT_ID_PATTERN, $placementId) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'AppPlacementDescriptor placementId "%s" must match ^[a-z][a-z0-9_.-]{2,63}$.',
                $placementId,
            ));
        }

        if (preg_match(self::APP_SLUG_PATTERN, $appSlug) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'AppPlacementDescriptor appSlug "%s" must be lowercase snake_case (2..32 chars).',
                $appSlug,
            ));
        }

        if (trim($title) === '') {
            throw new InvalidArgumentException('AppPlacementDescriptor title must not be empty.');
        }

        if (preg_match(self::ENTRYPOINT_PATTERN, $entrypoint) !== 1) {
            throw new InvalidArgumentException('AppPlacementDescriptor entrypoint must be a non-empty printable string without whitespace.');
        }

        if ($surfaceMode === PlacementSurfaceMode::SANDBOXED_IFRAME) {
            self::assertSandboxedIframeEntrypoint($entrypoint);
        }

        if ($requiredAppSlot !== null && preg_match(self::APP_SLOT_PATTERN, $requiredAppSlot) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'AppPlacementDescriptor requiredAppSlot "%s" must match (plan|app|addon|pack):<slug> (CF-12).',
                $requiredAppSlot,
            ));
        }

        if ($requiredPermission !== null && preg_match(self::PERMISSION_KEY_PATTERN, $requiredPermission) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'AppPlacementDescriptor requiredPermission "%s" must match <domain>.<resource>.<action>.',
                $requiredPermission,
            ));
        }

        self::assertTargetEntityTypes($targetEntityTypes, $slot);

        if ($sortOrder < 0) {
            throw new InvalidArgumentException('AppPlacementDescriptor sortOrder must be >= 0.');
        }
    }

    private static function assertSandboxedIframeEntrypoint(string $entrypoint): void
    {
        if (! str_starts_with($entrypoint, self::HTTPS_PREFIX)
            || filter_var($entrypoint, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('AppPlacementDescriptor sandboxed_iframe entrypoint must be an https:// URL with a valid host.');
        }

        $parts = parse_url($entrypoint);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ! is_string($host)
            || $host === '') {
            throw new InvalidArgumentException('AppPlacementDescriptor sandboxed_iframe entrypoint must be an https:// URL with a valid host.');
        }

        $bareHost = str_starts_with($host, '[') && str_ends_with($host, ']')
            ? substr($host, 1, -1)
            : $host;

        if (filter_var($bareHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            && filter_var($bareHost, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('AppPlacementDescriptor sandboxed_iframe entrypoint must be an https:// URL with a valid host.');
        }
    }

    /**
     * Runtime guard: list shape, key format, uniqueness and slot scoping are re-checked beyond static typing.
     *
     * @param  array<mixed>  $targets
     */
    private static function assertTargetEntityTypes(array $targets, PlacementSlot $slot): void
    {
        if (! array_is_list($targets)) {
            throw new InvalidArgumentException('AppPlacementDescriptor targetEntityTypes must be a list.');
        }

        if (! $slot->isEntityScoped() && $targets !== []) {
            throw new InvalidArgumentException(sprintf(
                'AppPlacementDescriptor global slot "%s" must not declare targetEntityTypes.',
                $slot->value,
            ));
        }

        $seen = [];
        foreach ($targets as $target) {
            if (! is_string($target)) {
                throw new InvalidArgumentException('AppPlacementDescriptor targetEntityTypes entries must be strings.');
            }

            if (preg_match(self::ENTITY_TYPE_KEY_PATTERN, $target) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'AppPlacementDescriptor targetEntityTypes entry "%s" must match lowercase snake_case <domain>.<entity>.',
                    $target,
                ));
            }

            if (isset($seen[$target])) {
                throw new InvalidArgumentException(sprintf(
                    'AppPlacementDescriptor target entity type "%s" is duplicated.',
                    $target,
                ));
            }

            $seen[$target] = true;
        }
    }
}
