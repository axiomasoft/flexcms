<?php

declare(strict_types=1);

namespace FlexCMS\Setup\Contracts;

use FlexCMS\Setup\InstallPlan;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\SiteScope;

/**
 * Allows optional modules (e.g. Storefront) to contribute idempotent
 * installation steps and post-install probes without Delivery importing them.
 */
interface SetupStepContributor
{
    public function stepKey(): string;

    public function appliesTo(InstallPlan $plan): bool;

    public function isApplied(SiteScope $site): bool;

    public function verify(SiteScope $site): void;

    public function run(SiteScope $site, VerifiedInstall $install, InstallPlan $plan): mixed;

    /**
     * Optional post-install HTTP probe path & expected substring.
     *
     * @return ?array{path: string, contains: string, errorCode: string}
     */
    public function probeExpectation(): ?array;
}
