<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Contracts;

/**
 * Allows optional modules (e.g. Storefront receiver lag) to register health
 * probes inspected by DeploymentHealth without core hardcoding container keys.
 */
interface HealthProbeContributor
{
    public function probeName(): string;

    /**
     * @param  array<string, mixed>  $metrics  Mutated to record probe metric values
     * @return bool True when healthy, false otherwise
     */
    public function check(array &$metrics): bool;
}
