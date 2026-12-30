<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Declares a tariff entitlement guard of an operation:
 * slots `(plan|app|addon|pack):<slug>` and feature keys `<domain>.<item>.(enabled|limit|days)`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class RequiresEntitlement
{
    public const string APP_SLOT_PATTERN = '/^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$/D';

    public const string FEATURE_KEY_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.(enabled|limit|days)$/D';

    public const string QUOTA_KEY_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,3}$/D';

    /**
     * @throws InvalidArgumentException when the guard is empty or malformed
     */
    public function __construct(
        public ?string $featureKey = null,
        public ?string $quotaKey = null,
        public ?string $appSlot = null,
        public bool $requiresUserSeat = false,
        public int $minRemaining = 1,
    ) {
        if ($featureKey === null && $quotaKey === null && $appSlot === null) {
            throw new InvalidArgumentException('RequiresEntitlement needs at least one of featureKey, quotaKey or appSlot.');
        }

        if ($appSlot !== null && preg_match(self::APP_SLOT_PATTERN, $appSlot) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RequiresEntitlement appSlot "%s" must match (plan|app|addon|pack):<slug> without nested colons.',
                $appSlot,
            ));
        }

        if ($featureKey !== null && preg_match(self::FEATURE_KEY_PATTERN, $featureKey) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RequiresEntitlement featureKey "%s" must match <domain>.<item>.(enabled|limit|days).',
                $featureKey,
            ));
        }

        if ($quotaKey !== null && preg_match(self::QUOTA_KEY_PATTERN, $quotaKey) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'RequiresEntitlement quotaKey "%s" must be a dotted lowercase snake_case key.',
                $quotaKey,
            ));
        }

        if ($requiresUserSeat && $appSlot === null) {
            throw new InvalidArgumentException('RequiresEntitlement requiresUserSeat demands an explicit appSlot.');
        }

        if ($minRemaining < 1) {
            throw new InvalidArgumentException('RequiresEntitlement minRemaining must be >= 1.');
        }
    }
}
