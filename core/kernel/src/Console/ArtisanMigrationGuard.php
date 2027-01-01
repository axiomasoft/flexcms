<?php

declare(strict_types=1);

namespace Flex\Kernel\Console;

use LogicException;

/** Policy for ad-hoc migration commands issued by a cell. */
final readonly class ArtisanMigrationGuard
{
    /** @param list<string> $allowedCells */
    public function __construct(
        private ?string $cellName = null,
        private array $allowedCells = ['central'],
    ) {}

    /** A directory name cannot grant DDL privileges. The host must identify its cell. */
    public function assertAllowed(?string $command): void
    {
        if ($command === null || preg_match('/\Amigrate(?::|\z)/i', trim($command)) !== 1) {
            return;
        }

        $normalizedCell = strtolower(trim($this->cellName ?? ''));
        if ($normalizedCell !== '' && in_array($normalizedCell, $this->allowedCells, true)) {
            return;
        }

        throw new LogicException(sprintf(
            'Artisan command "%s" is forbidden in tenant cell "%s"; run tenant migrations via the DAG manifest executor.',
            $command,
            $normalizedCell !== '' ? $normalizedCell : 'unknown',
        ));
    }
}
