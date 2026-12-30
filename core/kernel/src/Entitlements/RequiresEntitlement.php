<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Entitlements;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final readonly class RequiresEntitlement
{
    public function __construct(public string $featureKey, public ?string $requiredSlot = null)
    {
        if (strlen($featureKey) > 120 || preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+\z/', $featureKey) !== 1) {
            throw new InvalidArgumentException('Invalid feature key.');
        }
    }
}
