<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Types;

use FlexCMS\Content\Blueprints\FieldNamePolicy;

/**
 * Domain-specific forbidden shipping/commerce field names extracted from the legacy
 * studio-pickup Field class into examples/studio-pickup-demo (dev-only).
 */
final class PickupFieldNamePolicy
{
    /** @var list<string> */
    public const array FORBIDDEN_SHIPPING_NAMES = [
        'price',
        'price_minor',
        'minor',
        'currency',
        'tariff',
        'delivery_fee',
        'shipping_fee',
        'shipping_address',
        'shipping_status',
        'shipping_state',
        'execution_address',
        'stock',
        'on_hand',
        'reserved',
        'order_id',
        'checkout_id',
        'quote_id',
    ];

    /** @var list<string> */
    public const array FORBIDDEN_PREFIXES = [
        'shipping_',
        'commerz_',
        'checkout_',
        'tariff_',
    ];

    public static function create(): FieldNamePolicy
    {
        return FieldNamePolicy::forbid(
            exactNames: self::FORBIDDEN_SHIPPING_NAMES,
            prefixes: self::FORBIDDEN_PREFIXES,
            errorCode: 'shipping_coupling_forbidden',
            reasonLabel: 'Shipping/Commerce attributes are forbidden in Pickup editorial cards',
        );
    }
}
