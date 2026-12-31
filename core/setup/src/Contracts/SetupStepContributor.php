<?php

declare(strict_types=1);

namespace Flex\Setup\Contracts;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Setup\InstallPlan;
use Flex\Setup\VerifiedInstall;

/**
 * Allows optional modules (e.g. Store) to contribute idempotent
 * installation steps and post-install probes without Setup importing them.
 */
interface SetupStepContributor
{
    public function stepKey(): string;

    public function appliesTo(InstallPlan $plan): bool;

    public function isApplied(ExecutionContext $site): bool;

    public function verify(ExecutionContext $site): void;

    public function run(ExecutionContext $site, VerifiedInstall $install, InstallPlan $plan): mixed;

    /**
     * Optional post-install HTTP probe path & expected substring.
     *
     * @return ?array{path: string, contains: string, errorCode: string}
     */
    public function probeExpectation(): ?array;
}
