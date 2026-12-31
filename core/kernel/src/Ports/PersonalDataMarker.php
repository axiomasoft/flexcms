<?php

declare(strict_types=1);

namespace Flex\Kernel\Ports;

/**
 * Pure contract identifying personal data payloads and localization constraints.
 */
interface PersonalDataMarker
{
    public function dataCategory(): string;

    /**
     * @return list<string>
     */
    public function protectedFieldNames(): array;

    public function requiresLocalization(): bool;
}
