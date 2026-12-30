<?php

declare(strict_types=1);

namespace FlexCMS\Kernel;

use FlexCMS\Kernel\Console\ArtisanMigrationGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\ServiceProvider;

/**
 * Product-neutral Ring 0 kernel provider enforcing Level-2 protection against
 * ad-hoc Artisan `migrate*` execution outside authorized control-plane cells.
 */
final class KernelServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_MIGRATE_CELLS = ['central'];

    public function boot(): void
    {
        if (! $this->app->bound('events')) {
            return;
        }

        $this->app->make('events')->listen(
            CommandStarting::class,
            $this->guardCommandStarting(...),
        );
    }

    public function guardCommandStarting(CommandStarting $event): void
    {
        self::assertArtisanCommandAllowed(
            command: $event->command,
            cellName: $this->resolveCellName(),
            allowedCells: $this->resolveAllowedMigrateCells(),
        );
    }

    /** @param list<string> $allowedCells */
    public static function assertArtisanCommandAllowed(
        ?string $command,
        string $cellName,
        array $allowedCells = self::DEFAULT_ALLOWED_MIGRATE_CELLS,
    ): void {
        ArtisanMigrationGuard::assertAllowed($command, $cellName, $allowedCells);
    }

    private function resolveCellName(): string
    {
        if ($this->app->bound('config')) {
            $config = $this->app->make('config');
            $configured = $config->get('kernel.cell', $config->get('app.cell'));
            if (is_string($configured) && trim($configured) !== '') {
                return strtolower(trim($configured));
            }
        }

        return strtolower(basename($this->app->basePath()));
    }

    /** @return list<string> */
    private function resolveAllowedMigrateCells(): array
    {
        if (! $this->app->bound('config')) {
            return self::DEFAULT_ALLOWED_MIGRATE_CELLS;
        }

        $configured = $this->app->make('config')->get('kernel.allowed_migrate_cells');
        if (! is_array($configured) || $configured === []) {
            return self::DEFAULT_ALLOWED_MIGRATE_CELLS;
        }

        return array_values(array_map(
            static fn (mixed $cell): string => strtolower(trim((string) $cell)),
            $configured,
        ));
    }
}
