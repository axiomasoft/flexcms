<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Lifecycle;

use FlexCMS\Foundation\Modules\Contracts\ModuleStateStore;
use Illuminate\Database\DatabaseManager;

/**
 * Database-backed epoch-versioned module state store reading mod_modules / sys_settings.
 * Falls back safely to disabled / epoch 0 when queried before schema initialization.
 */
final readonly class DatabaseModuleStateStore implements ModuleStateStore
{
    public function __construct(
        private DatabaseManager $db,
        private ?string $connection = null,
        private string $modulesTable = 'mod_modules',
    ) {}

    public function currentEpoch(): int
    {
        $conn = $this->db->connection($this->connection);
        if (! $conn->getSchemaBuilder()->hasTable($this->modulesTable)) {
            return 0;
        }

        $row = $conn->selectOne("SELECT COALESCE(MAX(state_epoch), 0) AS epoch FROM {$this->modulesTable}");

        return is_object($row) && is_numeric($row->epoch ?? null) ? (int) $row->epoch : 0;
    }

    public function activeModules(): array
    {
        $conn = $this->db->connection($this->connection);
        if (! $conn->getSchemaBuilder()->hasTable($this->modulesTable)) {
            return [];
        }

        $rows = $conn->table($this->modulesTable)->get(['name', 'state']);
        $result = [];
        foreach ($rows as $row) {
            if (is_string($row->name ?? null) && is_string($row->state ?? null)) {
                $result[$row->name] = $row->state;
            }
        }

        return $result;
    }

    public function statusOf(string $module): string
    {
        return $this->activeModules()[$module] ?? 'disabled';
    }

    public function isModuleActive(string $module): bool
    {
        return $this->statusOf($module) === 'enabled';
    }

    public function setModuleState(string $module, string $status): int
    {
        $conn = $this->db->connection($this->connection);
        $nextEpoch = $this->currentEpoch() + 1;

        $updated = $conn->table($this->modulesTable)
            ->where('name', $module)
            ->update([
                'state' => $status,
                'state_epoch' => $nextEpoch,
            ]);

        if ($updated === 0) {
            $conn->table($this->modulesTable)->insert([
                'name' => $module,
                'state' => $status,
                'state_epoch' => $nextEpoch,
            ]);
        }

        return $nextEpoch;
    }
}
