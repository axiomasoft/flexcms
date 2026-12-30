<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Settings;

/**
 * Ordered settings cascade levels from most general (1) to most specific (7):
 * `GLOBAL -> PLAN_APP -> ACCOUNT -> COMPANY -> DEPARTMENT -> ACTIVE_ROLE -> USER`.
 */
enum SettingsScopeLevel: int
{
    case GLOBAL = 1;
    case PLAN_APP = 2;
    case ACCOUNT = 3;
    case COMPANY = 4;
    case DEPARTMENT = 5;
    case ACTIVE_ROLE = 6;
    case USER = 7;

    /**
     * Whether this level is more general (closer to `GLOBAL`) than $other.
     */
    #[\NoDiscard]
    public function isHigherThan(self $other): bool
    {
        return $this->value < $other->value;
    }
}
