<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Console;

use LogicException;

/** Policy for ad-hoc migration commands issued by a cell. */
final class ArtisanMigrationGuard
{
    /**
     * Blocks Artisan `migrate*` commands outside allowed cells to prevent
     * accidental creation or mutation of `public.migrations` (V3 Level-2 guard).
     *
     * @param  list<string>  $allowedCells
     */
    public static function assertAllowed(
        ?string $command,
        string $cellName,
        array $allowedCells,
    ): void {
        if ($command === null || preg_match('/\Amigrate(?::|\z)/i', trim($command)) !== 1) {
            return;
        }

        $normalizedCell = strtolower(trim($cellName));
        if ($normalizedCell !== '' && in_array($normalizedCell, $allowedCells, true)) {
            return;
        }

        throw new LogicException(sprintf(
            'Artisan command "%s" is forbidden in tenant cell "%s"; run tenant migrations via the DAG manifest executor.',
            $command,
            $normalizedCell !== '' ? $normalizedCell : 'unknown',
        ));
    }
}
