<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Internal;

use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Features\Contracts\FeatureFlags;
use Flex\Foundation\Features\Data\FeatureFlagDefinition as CoreFeatureFlagDefinition;
use Packman\Attributes\Internal;
use Packman\Features\Contracts\FeatureFlagsInterface;
use Packman\Features\Data\FeatureFlagDefinition;

/** Packman declares defaults; CoreX persists account feature state. */
#[Internal]
final readonly class PackmanFeatureFlags implements FeatureFlagsInterface
{
    public function __construct(private FeatureFlags $flags) {}

    public function define(FeatureFlagDefinition $def): void
    {
        $this->flags->define(new CoreFeatureFlagDefinition(
            key: $def->key,
            default: $def->default,
            module: $def->module,
            payload: $def->payload === null ? null : new JsonDocument($def->payload->canonicalJson),
        ));
    }
}
