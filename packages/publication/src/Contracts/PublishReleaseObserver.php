<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

/**
 * Optional boundary observer for release commit transaction milestones.
 * Replaces closure test hooks in PublishRelease method signatures.
 */
interface PublishReleaseObserver
{
    public function afterRoutes(int $releaseNo): void;

    public function beforeHeadAdvance(int $releaseNo): void;

    public function afterHeadAdvance(int $releaseNo): void;

    public function afterOutbox(int $releaseNo): void;
}
