<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Every physical table is owned by exactly one (space, component). Shared-table storage is not supported: a space
 * that needs another space's rows is an alias of it and owns no tables. Pure; compared case-insensitively because
 * MySQL on case-insensitive file systems folds table names.
 */
#[Internal]
final class StorageCollisionDetector
{
    /**
     * @param  list<array{identity: string, table: string, owner: string}>  $claims  table = physical name incl. connection prefix
     * @return list<string>
     */
    public static function problems(array $claims): array
    {
        $owners = [];
        $problems = [];

        foreach ($claims as $claim) {
            $key = $claim['identity']."\0".strtolower($claim['table']);

            if (! isset($owners[$key])) {
                $owners[$key] = $claim['owner'];

                continue;
            }

            $problems[] = "table [{$claim['table']}] on [{$claim['identity']}] is claimed by [{$owners[$key]}] and [{$claim['owner']}]; ".
                'give one space another tablePrefix()/connection or map the table';
        }

        return $problems;
    }
}
