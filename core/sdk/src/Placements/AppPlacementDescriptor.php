<?php

declare(strict_types=1);

namespace Flex\Sdk\Placements;

use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Entity\EntityTypeKey;
use Flex\Sdk\Operations\JsonSchemaValueObject;
use InvalidArgumentException;

/**
 * Backend-driven UI slot contribution (`AppPlacements`, SDK contract) letting native modules, industry
 * verticals and first-party separate-database sibling apps
 * render under one platform shell.
 */
final readonly class AppPlacementDescriptor implements JsonSchemaValueObject
{
    private const string PLACEMENT_ID_PATTERN = '/^[a-z][a-z0-9_.-]{2,63}$/D';

    private const string APP_SLUG_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/D';

    private const string ENTRYPOINT_PATTERN = '/^[\x21-\x7E]{1,2048}$/D';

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

        if ($requiredAppSlot !== null && preg_match(RequiresEntitlement::APP_SLOT_PATTERN, $requiredAppSlot) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'AppPlacementDescriptor requiredAppSlot "%s" must match (plan|app|addon|pack):<slug> (CF-12).',
                $requiredAppSlot,
            ));
        }

        if ($requiredPermission !== null && preg_match(RequiresPermission::PERMISSION_KEY_PATTERN, $requiredPermission) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'AppPlacementDescriptor requiredPermission "%s" must be a canonical permission key.',
                $requiredPermission,
            ));
        }

        self::assertTargetEntityTypes($targetEntityTypes, $slot);

        if ($sortOrder < 0) {
            throw new InvalidArgumentException('AppPlacementDescriptor sortOrder must be >= 0.');
        }
    }

    /**
     * @return array{
     *     placementId: string,
     *     appSlug: string,
     *     slot: string,
     *     surfaceMode: string,
     *     title: string,
     *     entrypoint: string,
     *     requiredAppSlot: ?string,
     *     requiredPermission: ?string,
     *     targetEntityTypes: list<string>,
     *     sortOrder: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'placementId' => $this->placementId,
            'appSlug' => $this->appSlug,
            'slot' => $this->slot->value,
            'surfaceMode' => $this->surfaceMode->value,
            'title' => $this->title,
            'entrypoint' => $this->entrypoint,
            'requiredAppSlot' => $this->requiredAppSlot,
            'requiredPermission' => $this->requiredPermission,
            'targetEntityTypes' => $this->targetEntityTypes,
            'sortOrder' => $this->sortOrder,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        // Treat invalid optional guards as malformed input. Dropping them would
        // convert a restricted placement into an unconditional contribution.
        if (! is_string($data['slot'] ?? null) || ! is_string($data['surfaceMode'] ?? null)) {
            throw new InvalidArgumentException('Placement slot and surfaceMode must be strings.');
        }
        try {
            $data['slot'] = PlacementSlot::from($data['slot']);
            $data['surfaceMode'] = PlacementSurfaceMode::from($data['surfaceMode']);

            return new self(...$data);
        } catch (\Error $e) {
            throw new InvalidArgumentException('Invalid placement fields.', previous: $e);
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

            if (preg_match(EntityTypeKey::PATTERN, $target) !== 1) {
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
