<?php

declare(strict_types=1);

namespace Flex\Schema\Enums;

use Packman\Schema\Enums\SchemaScope;

/**
 * Packman ownership is scoped even when Central and Tenant use one database.
 * Dedicated connections provide their own lifecycle infrastructure.
 */
enum ModuleJournal: string
{
    case Central = 'central';
    case Tenant = 'tenant';

    public static function forScope(SchemaScope $scope): self
    {
        return match ($scope) {
            SchemaScope::Central => self::Central,
            SchemaScope::Tenant, SchemaScope::Dedicated => self::Tenant,
        };
    }

    public static function prerequisite(SchemaScope $scope): ?string
    {
        return $scope === SchemaScope::Dedicated ? null : 'axiomasoft/packman-modules:'.$scope->value;
    }

    public function table(): string
    {
        return match ($this) {
            self::Central => 'mod_central_records',
            self::Tenant => 'mod_records',
        };
    }
}
